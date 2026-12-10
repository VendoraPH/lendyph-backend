<?php

namespace App\Services\VendorUsage;

use App\Models\BillableEvent;
use App\Models\VendorUsageSetting;
use LogicException;

/**
 * The site's two keys (CRM sales wave S4):
 *
 * - the HMAC secret (S4-L4) behind each event's `ref`: the lowercase hex of
 *   HMAC-SHA256(secret, "{event_type}:{loan_id}"), so a reversal carries its
 *   charge's `ref`, and the CRM sees neither the loan id nor its number;
 * - the Ed25519 key pair (S4-L11) that signs the monthly CSV, so the CRM can
 *   check a file with the public key but never forge one.
 *
 * Both are made once, when the feed is first turned on or the first token is
 * issued (VendorUsageSettings), and never rotated: a new secret would give
 * every event a new `ref` and duplicate it in the CRM.
 */
final class VendorUsageKeys
{
    public const REFERENCE_SECRET = 'reference secret';

    public const SIGNING_PAIR = 'signing key pair';

    /**
     * Fill in the keys the row lacks, each on its own: a stored HMAC secret is
     * never overwritten (a new one would change every `ref`), and a stored
     * signing pair is never replaced. The caller holds the row's lock, so two
     * first switch-ons make them once.
     *
     * @return list<string> what it made, of self::REFERENCE_SECRET and self::SIGNING_PAIR
     */
    public static function ensure(VendorUsageSetting $setting): array
    {
        $made = [];

        if (! is_string($setting->hmac_secret) || $setting->hmac_secret === '') {
            $setting->forceFill(['hmac_secret' => bin2hex(random_bytes(32))]);
            $made[] = self::REFERENCE_SECRET;
        }

        if (! self::hasSigningPair($setting)) {
            $pair = sodium_crypto_sign_keypair();

            $setting->forceFill([
                'signing_secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
                'signing_public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            ]);

            sodium_memzero($pair);
            $made[] = self::SIGNING_PAIR;
        }

        return $made;
    }

    /**
     * What ensure() made, in words for an audit row ("the site's reference
     * secret and signing key pair made"), or null when it made nothing.
     *
     * @param  list<string>  $made
     */
    public static function madeInWords(array $made): ?string
    {
        return $made === [] ? null : "the site's ".implode(' and ', $made).' made';
    }

    /** Whether both halves of the signing pair are stored. */
    private static function hasSigningPair(VendorUsageSetting $setting): bool
    {
        return is_string($setting->signing_secret_key) && $setting->signing_secret_key !== ''
            && is_string($setting->signing_public_key) && $setting->signing_public_key !== '';
    }

    /** The event's anonymous reference. */
    public static function ref(VendorUsageSetting $setting, string $eventType, int $loanId): string
    {
        return hash_hmac('sha256', $eventType.':'.$loanId, self::secret($setting));
    }

    public static function refOf(VendorUsageSetting $setting, BillableEvent $event): string
    {
        return self::ref($setting, $event->event_type, (int) $event->loan_id);
    }

    /** The first 16 hex characters of the SHA-256 of the raw 32-byte public key, or null before the keys exist. */
    public static function fingerprint(VendorUsageSetting $setting): ?string
    {
        $public = self::publicKeyBytes($setting);

        return $public === null ? null : substr(hash('sha256', $public), 0, 16);
    }

    /** The raw 32-byte public key, or null before the keys exist. */
    public static function publicKeyBytes(VendorUsageSetting $setting): ?string
    {
        $encoded = $setting->signing_public_key;

        if (! is_string($encoded) || $encoded === '') {
            return null;
        }

        $bytes = base64_decode($encoded, true);

        return is_string($bytes) && strlen($bytes) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $bytes : null;
    }

    /** The detached Ed25519 signature of `$message`, base64. */
    public static function sign(VendorUsageSetting $setting, string $message): string
    {
        $secret = base64_decode((string) $setting->signing_secret_key, true);

        if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new LogicException('The Vendora Billing Link has no signing key yet.');
        }

        $signature = sodium_crypto_sign_detached($message, $secret);
        sodium_memzero($secret);

        return base64_encode($signature);
    }

    private static function secret(VendorUsageSetting $setting): string
    {
        $secret = $setting->hmac_secret;

        if (! is_string($secret) || $secret === '') {
            throw new LogicException('The Vendora Billing Link has no reference secret yet.');
        }

        return $secret;
    }
}
