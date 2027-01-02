<?php

namespace App\Http\Requests\Repayment;

use App\Services\Modules\FeatureSwitches;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Validator;

/**
 * A payment void: the reason, and the signed-in person's own password.
 *
 * The password is checked whenever it is sent, and required while the switch
 * is on. Everything here that reads it runs after authorize() and the route's
 * branch check, so nobody without `payments:void` learns whether it was right.
 */
class VoidRepaymentRequest extends FormRequest
{
    /** The feature switch that makes the password required (FeatureSwitches), off by default. */
    public const PASSWORD_SWITCH = 'void_payment_password';

    /** Wrong passwords one person may send in WINDOW_SECONDS before waiting. */
    public const MAX_WRONG_PASSWORDS = 5;

    public const WINDOW_SECONDS = 60;

    public const PASSWORD_REQUIRED = 'Enter your password to void this payment. If you already did, reload the page and try again.';

    public function authorize(): bool
    {
        return $this->user()->can('payments:void');
    }

    /**
     * A sent password is `required` whatever the switch says: the framework
     * skips every other rule for a text made only of blanks.
     */
    public function rules(FeatureSwitches $switches): array
    {
        $required = $this->sendsPassword() || $switches->enabled(self::PASSWORD_SWITCH);

        return [
            'void_reason' => ['required', 'string', 'max:1000'],
            'password' => ['bail', $required ? 'required' : 'nullable', 'string', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return ['password.required' => self::PASSWORD_REQUIRED];
    }

    /**
     * Every try is counted before the password is checked, so requests sent
     * together can't slip past the limit, and a right password clears the count.
     * That happens after the rules: a rule is handed the password itself, and
     * a failure inside it would log it.
     */
    public function withValidator(Validator $validator): void
    {
        if (! $this->sendsPassword()) {
            return;
        }

        if (RateLimiter::hit($this->triesKey(), self::WINDOW_SECONDS) > self::MAX_WRONG_PASSWORDS) {
            throw $this->tooManyWrongPasswords(max(1, RateLimiter::availableIn($this->triesKey())));
        }

        $validator->after(function (Validator $validator): void {
            if (! $validator->errors()->has('password')) {
                RateLimiter::clear($this->triesKey());
            }
        });
    }

    /** An empty text arrives as null, so it reads as no password sent. */
    private function sendsPassword(): bool
    {
        return is_string($this->input('password'));
    }

    private function triesKey(): string
    {
        return 'void-payment-password:'.$this->user()->getKey();
    }

    private function tooManyWrongPasswords(int $seconds): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'message' => 'Too many wrong passwords. Wait '.$seconds.' '.($seconds === 1 ? 'second' : 'seconds').', then try again.',
            'retry_after' => $seconds,
        ], 429, ['Retry-After' => $seconds]));
    }
}
