<?php

namespace Tests\Feature\VendorSettings;

use App\Models\User;
use App\Services\VendorSettings\VendorSettingsLinks;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The Vendora Settings Link in tests: the code switch and the site's switch
 * on, a fresh `vs_` token issued by the seeded super admin, and channel calls
 * made as Vendora CRM (no sign-in, the bearer value given, a chosen address).
 */
trait VendorSettingsTestHelpers
{
    protected const CRM_ADDRESS = '203.0.113.9';

    protected const CHANNEL = '/api/vendor-settings/v1/settings';

    protected function siteSuperAdmin(): User
    {
        return User::query()->where('username', 'super_admin')->firstOrFail();
    }

    /** The code switch and the site's switch on, and a fresh token. */
    protected function linkOn(array $link = []): string
    {
        config(['vendor_settings.enabled' => true, 'vendor_usage.site_host' => 'binhs-coop-staging.lendyph.com']);
        $links = app(VendorSettingsLinks::class);
        $links->update(['enabled' => true] + $link, $this->siteSuperAdmin());

        return $links->issueToken($this->siteSuperAdmin())['token'];
    }

    /** A call as Vendora's CRM: no sign-in, the bearer value given, from `$address`. */
    protected function crm(string $method, ?string $token, array $body = [], array $headers = [], string $address = self::CRM_ADDRESS): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        if ($token !== null) {
            $this->withToken($token);
        }

        return $this->withHeaders($headers)->json($method, self::CHANNEL, $body);
    }

    /** The current version, read as the CRM reads it. */
    protected function versionFor(string $token): string
    {
        return (string) $this->crm('GET', $token)->assertOk()->json('version');
    }

    /** A PATCH as the CRM, at the current version unless one is given. */
    protected function change(string $token, array $changes, ?string $version = null, ?string $key = null, array $extra = []): TestResponse
    {
        $body = [
            'version' => $version ?? $this->versionFor($token),
            'changes' => $changes,
            'actor' => ['name' => 'Arvin Edubas', 'crm_user_id' => 4],
            ...$extra,
        ];

        return $this->crm('PATCH', $token, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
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
