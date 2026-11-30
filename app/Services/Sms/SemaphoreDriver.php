<?php

namespace App\Services\Sms;

use App\Services\Reminders\Drivers\DriverResult;
use App\Services\Reminders\Drivers\OutgoingReminder;
use App\Services\Reminders\Drivers\ReminderDriver;
use App\Services\Reminders\SmsParts;
use App\Support\PhilippineMobile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one text through Semaphore (https://semaphore.co/docs): a form POST of
 * `apikey`, `number`, `message` and `sendername` to `/messages`, or to
 * `/priority` for a security code. It is handed out only while every SMS gate
 * is open (SmsGate), and checks them again before each send.
 *
 * - The number is sent as 639XXXXXXXXX; anything that isn't a Philippine
 *   mobile is refused without a call. Outside production only a number on the
 *   staff allow-list is sent to.
 * - An optional notice goes only with the member's consent; payment reminders
 *   and security codes are outside it.
 * - The text is sent as rendered ("PHP 2,500.00" on SMS), never rewritten. One
 *   longer than `max_parts` parts, or starting with "TEST" (which Semaphore
 *   drops without sending), is refused without a call.
 * - A connection that never opened is tried once more. Anything that may have
 *   reached Semaphore (a timeout after connecting, a 5xx, an unreadable
 *   answer) is never resent, so a member is never texted twice.
 * - The key is sent in the form body, never in the address, and never logged;
 *   log lines hold the message id, the reason code and the HTTP status only.
 */
class SemaphoreDriver implements ReminderDriver
{
    /** cURL errors raised before any byte of the request left: no host, no proxy, no connection, failed TLS handshake. */
    private const NEVER_CONNECTED = [5, 6, 7, 35, 60];

    public function __construct(private readonly SmsGate $gate) {}

    public function name(): string
    {
        return 'semaphore';
    }

    public function reachesNobody(): bool
    {
        return false;
    }

    public function creditsRemaining(): ?int
    {
        return null;
    }

    public function send(OutgoingReminder $reminder): DriverResult
    {
        if ($reminder->channel !== 'sms' || ! $this->gate->open()) {
            return DriverResult::notSetUp();
        }

        $number = PhilippineMobile::normalise($reminder->recipient);

        $refusal = match (true) {
            $number === null => DriverResult::permanentFailure('invalid_number', 'Not a valid Philippine mobile number', 'rejected'),
            ! $this->gate->mayReach($number) => DriverResult::notRetried('not_on_allow_list', 'Recipient is not on the allow-list'),
            ! $reminder->consentAllows() => DriverResult::notRetried('no_consent', 'The member has not agreed to receive notices electronically'),
            trim($reminder->body) === '' => DriverResult::notRetried('empty_message', 'The text is empty'),
            preg_match('/^\s*test/i', $reminder->body) === 1 => DriverResult::notRetried('starts_with_test', 'Semaphore drops a text that starts with "TEST"; change its wording'),
            SmsParts::count($reminder->body) > $this->maxParts() => DriverResult::notRetried('message_too_long', "The text is longer than {$this->maxParts()} SMS parts"),
            default => null,
        };

        if ($refusal !== null) {
            return $this->logged($reminder, $refusal);
        }

        return $this->logged($reminder, $this->post($reminder, (string) $number));
    }

    private function post(OutgoingReminder $reminder, string $number): DriverResult
    {
        $path = $reminder->kind === OutgoingReminder::KIND_SECURITY_CODE ? '/priority' : '/messages';
        $form = array_filter([
            'apikey' => trim((string) config('sms.semaphore.api_key')),
            'number' => $number,
            'message' => $reminder->body,
            'sendername' => trim((string) config('sms.semaphore.sender_name', '')),
        ], fn (string $value): bool => $value !== '');

        for ($try = 1; ; $try++) {
            try {
                $response = Http::asForm()->acceptJson()
                    ->connectTimeout((int) config('sms.semaphore.connect_timeout', 5))
                    ->timeout((int) config('sms.semaphore.timeout', 15))
                    ->post(rtrim((string) config('sms.semaphore.base_url'), '/').$path, $form);

                return $this->read($response);
            } catch (ConnectionException $e) {
                if (! self::neverConnected($e)) {
                    return DriverResult::notRetried('provider_no_answer', 'Semaphore did not answer in time; not sent again, as it may have been sent');
                }

                if ($try >= 2) {
                    return DriverResult::temporaryFailure('provider_unreachable', 'Semaphore could not be reached');
                }
            } catch (Throwable $e) {
                Log::error('The Semaphore driver failed unexpectedly; the text is not sent again.', [
                    'message_id' => $reminder->messageId,
                    'exception_class' => $e::class,
                ]);

                return DriverResult::notRetried('provider_error', 'Sending failed; not sent again, as it may have been sent');
            }
        }
    }

    /**
     * Semaphore answers a send with a list of message objects (`message_id`,
     * `status`: Queued, Pending, Sent, Failed or Refunded). Its error answers
     * aren't documented: a refused key, no credits and field errors are
     * recognised by status, field name or wording, and anything else on a
     * 2xx is treated as possibly sent.
     */
    private function read(Response $response): DriverResult
    {
        $status = $response->status();
        $json = $response->json();
        $first = is_array($json) && array_is_list($json) && is_array($json[0] ?? null) ? $json[0] : null;

        if ($response->successful() && $first !== null && filled($first['message_id'] ?? null)) {
            $reference = mb_substr((string) $first['message_id'], 0, 191);
            $providerStatus = mb_substr(strtolower(trim((string) ($first['status'] ?? ''))), 0, 32) ?: null;

            return in_array($providerStatus, ['failed', 'refunded'], true)
                ? DriverResult::notRetried('provider_failed', 'The mobile network refused the text', $reference, $providerStatus)
                : DriverResult::sent($reference, providerStatus: $providerStatus);
        }

        $fields = is_array($json) ? array_map('strval', array_keys($first ?? $json)) : [];
        $words = strtolower($response->body());

        return match (true) {
            in_array($status, [401, 403], true), in_array('apikey', $fields, true), str_contains($words, 'api key') || str_contains($words, 'apikey') => DriverResult::notRetried('provider_key_refused', 'Semaphore refused the API key'),
            $status >= 500 => DriverResult::notRetried('provider_error', 'Semaphore had an error; not sent again, as it may have been sent'),
            $status === 402, str_contains($words, 'credit'), str_contains($words, 'balance') => DriverResult::temporaryFailure('provider_no_credits', 'The Semaphore account has no credits left'),
            $status === 429 => DriverResult::temporaryFailure('provider_rate_limited', 'Semaphore asked to slow down'),
            in_array('number', $fields, true) => DriverResult::permanentFailure('invalid_number', 'Semaphore refused the mobile number', 'rejected'),
            in_array('sendername', $fields, true) => DriverResult::notRetried('provider_sender_name', 'Semaphore refused the sender name'),
            in_array('message', $fields, true) => DriverResult::notRetried('provider_message_refused', 'Semaphore refused the text'),
            $response->successful() => DriverResult::notRetried('provider_unreadable', 'Semaphore\'s answer could not be read; not sent again, as it may have been sent'),
            default => DriverResult::notRetried('provider_refused', 'Semaphore refused the text'),
        };
    }

    /** Whether the connection failed before the request could have reached Semaphore. */
    private static function neverConnected(ConnectionException $e): bool
    {
        $message = $e->getMessage();
        $previous = $e->getPrevious();
        $context = $previous !== null && method_exists($previous, 'getHandlerContext') ? (array) $previous->getHandlerContext() : [];
        $errno = isset($context['errno']) ? (int) $context['errno'] : (preg_match('/cURL error (\d+)/', $message, $match) === 1 ? (int) $match[1] : null);

        if ($errno === 28) {
            return preg_match('/\b(?:Connection|Resolving) timed out\b/i', $message) === 1;
        }

        return in_array($errno, self::NEVER_CONNECTED, true);
    }

    private function maxParts(): int
    {
        return max(1, (int) config('sms.semaphore.max_parts', 6));
    }

    /** One log line per hand-over that wasn't plainly accepted: ids and codes only, never the key, the text or the number. */
    private function logged(OutgoingReminder $reminder, DriverResult $result): DriverResult
    {
        if ($result->outcome === DriverResult::SENT) {
            return $result;
        }

        $context = [
            'message_id' => $reminder->messageId,
            'queue_item_id' => $reminder->queueItemId,
            'kind' => $reminder->kind,
            'recipient' => $reminder->maskedRecipient,
            'outcome' => $result->outcome,
            'reason_code' => $result->reasonCode,
        ];

        in_array($result->reasonCode, ['provider_key_refused', 'provider_no_credits'], true)
            ? Log::critical('Semaphore can\'t send: '.$result->reason.'.', $context)
            : Log::warning('A text was not sent through Semaphore.', $context);

        return $result;
    }
}
