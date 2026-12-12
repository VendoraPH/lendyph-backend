<?php

namespace App\Services\VendorSettings;

use App\Services\VendorUsage\VendorUsageSite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use SodiumException;

/**
 * Vendora CRM's signed requests on the settings channel (Vendora Settings
 * Link, contract §8).
 *
 * The CRM signs each request with its own Ed25519 key, and this deploy trusts
 * the public keys in `VENDOR_CRM_PUBLIC_KEYS` (`keyid:base64,...`). A request
 * carries `X-Vendora-Key`, `X-Vendora-Timestamp`, `X-Vendora-Nonce` and
 * `X-Vendora-Signature`, the signature over
 * "vendora-settings-v1\n" METHOD "\n" host "\n" path "\n" timestamp "\n" nonce "\n" sha256hex(body),
 * where host is this site's own (VendorUsageSite::host()), path the request
 * path without its query string, and the body "" for a GET.
 *
 * It is checked in this order, and refused at the first failure: no query
 * string (the path is signed without one), the key id is listed, the
 * signature verifies, the timestamp is within 300 seconds, the nonce is 32
 * lowercase hex characters, and the nonce hasn't been used within
 * NONCE_SECONDS (longer than the whole window either side, so a replay can't
 * outlive its nonce). Only a request whose signature verifies is weighed any
 * further or spends a nonce, so nobody can burn the CRM's nonces or fill the
 * audit trail. The nonces live in the shared cache: with an `array` or `null`
 * store they couldn't be counted across requests, so nothing is accepted
 * then.
 *
 * signedByCrm() says whether a refusal came after the signature verified
 * (a stale time, a malformed or reused nonce): only those are audited.
 *
 * The answer is worked out once per request (the limiter and the middleware
 * both read it) and kept on the request.
 */
final class VendorCrmSignature
{
    public const PREFIX = 'vendora-settings-v1';

    public const WINDOW_SECONDS = 300;

    public const NONCE_SECONDS = 2 * self::WINDOW_SECONDS + 60;

    public const HEADER_KEY = 'X-Vendora-Key';

    public const HEADER_TIMESTAMP = 'X-Vendora-Timestamp';

    public const HEADER_NONCE = 'X-Vendora-Nonce';

    public const HEADER_SIGNATURE = 'X-Vendora-Signature';

    public const OK = 'ok';

    public const UNSIGNED = 'unsigned';

    public const QUERY_STRING = 'query_string';

    public const UNKNOWN_KEY = 'unknown_key';

    public const STALE = 'stale';

    public const BAD_NONCE = 'bad_nonce';

    public const BAD_SIGNATURE = 'bad_signature';

    public const REUSED_NONCE = 'reused_nonce';

    public const NO_SHARED_CACHE = 'no_shared_cache';

    /** Each refusal in words, for the audit row. */
    public const WORDS = [
        self::UNSIGNED => 'it carried no signature',
        self::QUERY_STRING => 'it carried a query string',
        self::UNKNOWN_KEY => "its key isn't one this site trusts",
        self::STALE => 'its time was more than 5 minutes off',
        self::BAD_NONCE => 'its nonce was malformed',
        self::BAD_SIGNATURE => "its signature didn't verify",
        self::REUSED_NONCE => 'its nonce was already used within 11 minutes',
        self::NO_SHARED_CACHE => 'this server has no shared cache to remember nonces',
    ];

    private const ATTRIBUTE = 'vendor_crm_signature';

    private const NOT_SHARED = ['array', 'null'];

    /**
     * The trusted keys: key id => 32-byte public key. Entries that aren't
     * `keyid:base64` of a 32-byte key are skipped.
     *
     * @return array<string, string>
     */
    public static function keys(): array
    {
        $keys = [];

        foreach (explode(',', (string) config('vendor_settings.public_keys')) as $entry) {
            [$id, $encoded] = array_pad(explode(':', trim($entry), 2), 2, '');
            $raw = base64_decode($encoded, true);

            if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) === 1 && is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $keys[$id] = $raw;
            }
        }

        return $keys;
    }

    /** The message the CRM signs. */
    public static function message(string $method, string $host, string $path, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", [self::PREFIX, strtoupper($method), $host, $path, $timestamp, $nonce, hash('sha256', $body)]);
    }

    /** Whether the cache can remember nonces across requests. */
    public static function cacheIsShared(): bool
    {
        $store = config('cache.default');
        $driver = is_string($store) ? config('cache.stores.'.$store.'.driver') : null;

        return is_string($driver) && ! in_array($driver, self::NOT_SHARED, true);
    }

    /** Whether a refusal came after the CRM's signature verified (only those are audited). */
    public static function signedByCrm(string $result): bool
    {
        return in_array($result, [self::STALE, self::BAD_NONCE, self::REUSED_NONCE], true);
    }

    /**
     * The request's verdict: `ok` with its key id, or the refusal.
     *
     * @return array{result: string, key_id: string|null}
     */
    public static function verify(Request $request): array
    {
        if (! $request->attributes->has(self::ATTRIBUTE)) {
            $request->attributes->set(self::ATTRIBUTE, self::check($request));
        }

        return $request->attributes->get(self::ATTRIBUTE);
    }

    /** @return array{result: string, key_id: string|null} */
    private static function check(Request $request): array
    {
        $refuse = fn (string $result, ?string $keyId = null): array => ['result' => $result, 'key_id' => $keyId];

        if (! self::cacheIsShared()) {
            return $refuse(self::NO_SHARED_CACHE);
        }

        $keyId = (string) $request->headers->get(self::HEADER_KEY, '');
        $timestamp = (string) $request->headers->get(self::HEADER_TIMESTAMP, '');
        $nonce = (string) $request->headers->get(self::HEADER_NONCE, '');
        $signature = base64_decode((string) $request->headers->get(self::HEADER_SIGNATURE, ''), true);

        if ($keyId === '' || $timestamp === '' || $nonce === '' || $signature === false || $signature === '') {
            return $refuse(self::UNSIGNED);
        }

        if ((string) $request->getQueryString() !== '') {
            return $refuse(self::QUERY_STRING);
        }

        $key = self::keys()[$keyId] ?? null;

        if ($key === null) {
            return $refuse(self::UNKNOWN_KEY);
        }

        $message = self::message($request->getMethod(), VendorUsageSite::host(), $request->getPathInfo(), $timestamp, $nonce, (string) $request->getContent());

        try {
            $valid = strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES && sodium_crypto_sign_verify_detached($signature, $message, $key);
        } catch (SodiumException) {
            $valid = false;
        }

        if (! $valid) {
            return $refuse(self::BAD_SIGNATURE, $keyId);
        }

        if (preg_match('/^\d{1,12}$/', $timestamp) !== 1 || abs(now()->getTimestamp() - (int) $timestamp) > self::WINDOW_SECONDS) {
            return $refuse(self::STALE, $keyId);
        }

        if (preg_match('/^[0-9a-f]{32}$/', $nonce) !== 1) {
            return $refuse(self::BAD_NONCE, $keyId);
        }

        if (! Cache::add('vendor-settings:nonce:'.$keyId.':'.$nonce, true, self::NONCE_SECONDS)) {
            return $refuse(self::REUSED_NONCE, $keyId);
        }

        return ['result' => self::OK, 'key_id' => $keyId];
    }
}
