<?php

namespace Tests\Feature\VendorSettings;

use App\Models\User;
use App\Services\VendorSettings\VendorCrmSignature;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The Vendora Settings Link in tests (contract §8): a throwaway Ed25519 pair
 * stands in for Vendora CRM's, the site trusts its public key, and channel
 * calls are made as the CRM, signed, with no sign-in.
 */
trait VendorSettingsTestHelpers
{
    protected const CRM_ADDRESS = '203.0.113.9';

    protected const CHANNEL = '/api/vendor-settings/v1/settings';

    protected const SITE_HOST = 'binhs-coop-staging.lendyph.com';

    protected const KEY_ID = 'crm-test-1';

    protected string $crmSecretKey = '';

    protected function siteSuperAdmin(): User
    {
        return User::query()->where('username', 'super_admin')->firstOrFail();
    }

    /** The code switch on, the site host set and a fresh CRM key pair trusted; returns the key id. */
    protected function linkOn(): string
    {
        $pair = sodium_crypto_sign_keypair();
        $this->crmSecretKey = sodium_crypto_sign_secretkey($pair);

        config([
            'cache.default' => 'database',
            'vendor_settings.enabled' => true,
            'vendor_settings.public_keys' => self::KEY_ID.':'.base64_encode(sodium_crypto_sign_publickey($pair)),
            'vendor_usage.site_host' => self::SITE_HOST,
        ]);

        return self::KEY_ID;
    }

    /**
     * The signing headers for a request, as the CRM sends them.
     *
     * @param  array{key?: string, timestamp?: int, nonce?: string, host?: string, secret?: string, path?: string}  $overrides
     * @return array<string, string>
     */
    protected function signed(string $method, string $body, array $overrides = []): array
    {
        $timestamp = (string) ($overrides['timestamp'] ?? now()->getTimestamp());
        $nonce = $overrides['nonce'] ?? bin2hex(random_bytes(16));
        $message = VendorCrmSignature::message($method, $overrides['host'] ?? self::SITE_HOST, $overrides['path'] ?? self::CHANNEL, $timestamp, $nonce, $body);

        return [
            VendorCrmSignature::HEADER_KEY => $overrides['key'] ?? self::KEY_ID,
            VendorCrmSignature::HEADER_TIMESTAMP => $timestamp,
            VendorCrmSignature::HEADER_NONCE => $nonce,
            VendorCrmSignature::HEADER_SIGNATURE => base64_encode(sodium_crypto_sign_detached($message, $overrides['secret'] ?? $this->crmSecretKey)),
        ];
    }

    /**
     * A call as Vendora's CRM: no sign-in, signed (unless `$headers` is given
     * whole with `$sign` false), from `$address`.
     *
     * @param  array<string, mixed>|null  $body
     */
    protected function crm(string $method, ?array $body = null, array $headers = [], bool $sign = true, array $overrides = [], string $address = self::CRM_ADDRESS): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $raw = $body === null ? '' : (string) json_encode($body);
        $server = ['REMOTE_ADDR' => $address, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        $all = $sign ? [...$this->signed($method, $raw, $overrides), ...$headers] : $headers;

        foreach ($all as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call($method, self::CHANNEL, [], [], [], $server, $raw);
    }

    /** The current version, read as the CRM reads it. */
    protected function version(): string
    {
        return (string) $this->crm('GET')->assertOk()->json('version');
    }

    /** A PATCH as the CRM, at the current version unless one is given. */
    protected function change(array $changes, ?string $version = null, ?string $key = null, array $extra = []): TestResponse
    {
        $body = [
            'version' => $version ?? $this->version(),
            'changes' => $changes,
            'actor' => ['name' => 'Arvin Edubas', 'crm_user_id' => 4],
            ...$extra,
        ];

        return $this->crm('PATCH', $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /**
     * The listed settings by key.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function settingsByKey(TestResponse $response): array
    {
        $byKey = [];

        foreach ((array) $response->json('settings') as $row) {
            $byKey[$row['key']] = $row;
        }

        return $byKey;
    }
}
