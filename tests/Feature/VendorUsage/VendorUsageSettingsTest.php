<?php

namespace Tests\Feature\VendorUsage;

use App\Models\AuditLog;
use App\Models\VendorUsageSetting;
use App\Models\VendorUsageToken;
use App\Services\VendorUsage\VendorUsageCsv;
use App\Services\VendorUsage\VendorUsageKeys;
use App\Services\VendorUsage\VendorUsageSettings;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The usage feed's settings (CRM sales wave S4, contract B), now turned only
 * from Vendora CRM (Vendora Settings Link §8): the keys made once and audited,
 * the token stored hashed, rotation, and the signed monthly CSV. The site's
 * own Billing Link page and routes are gone.
 */
class VendorUsageSettingsTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorUsageTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        config(['cache.default' => 'database', 'vendor_usage.enabled' => true, 'vendor_usage.site_host' => 'mcc.lendyph.com']);
    }

    private function service(): VendorUsageSettings
    {
        return app(VendorUsageSettings::class);
    }

    public function test_the_billing_link_routes_are_gone_from_the_site(): void
    {
        $token = $this->tokenFor($this->superAdmin());

        foreach ([['GET', ''], ['PATCH', ''], ['POST', '/token'], ['DELETE', '/token'], ['GET', '/pulls'], ['GET', '/billed-events'], ['GET', '/export?month=2026-11']] as [$method, $path]) {
            $this->asToken($token, $method, '/api/settings/vendor-usage'.$path)->assertNotFound();
        }
    }

    public function test_turning_the_feed_on_makes_the_keys_once_and_is_audited_in_words(): void
    {
        $this->service()->update(['enabled' => true], $this->superAdminUser());

        $setting = VendorUsageSetting::current();
        $secret = $setting->hmac_secret;
        $public = $setting->signing_public_key;
        $this->assertNotNull($setting->first_enabled_at);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) VendorUsageKeys::fingerprint($setting));
        $raw = (array) DB::table('vendor_usage_settings')->first();
        $this->assertNotSame($secret, $raw['hmac_secret'], 'the secret is stored encrypted');

        $this->service()->update(['enabled' => false], $this->superAdminUser());
        $this->service()->update(['enabled' => true, 'amounts_shared' => true], $this->superAdminUser());
        $this->service()->update(['enabled' => true], $this->superAdminUser());

        $this->assertSame($secret, VendorUsageSetting::current()->hmac_secret);
        $this->assertSame($public, VendorUsageSetting::current()->signing_public_key);
        $this->assertSame([
            "Vendora Billing Link changed: the usage feed turned on; the site's reference secret and signing key pair made.",
            'Vendora Billing Link changed: the usage feed turned off.',
            'Vendora Billing Link changed: the usage feed turned on; loan amounts shared with Vendora.',
        ], AuditLog::query()->where('action', 'vendor_usage_settings_changed')->orderBy('id')->pluck('description')->all());
    }

    public function test_the_token_is_stored_only_as_its_hash_and_rotating_revokes_the_old_one(): void
    {
        $this->service()->update(['enabled' => true], $this->superAdminUser());
        $old = $this->service()->issueToken($this->superAdminUser());

        $this->assertMatchesRegularExpression('/^vu_[A-Za-z0-9_-]{43}$/', $old);
        $this->assertSame(hash('sha256', $old), VendorUsageToken::query()->sole()->token_hash);
        $everything = json_encode([DB::table('vendor_usage_tokens')->get(), DB::table('vendor_usage_settings')->get(), AuditLog::query()->get()], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(substr($old, 3), $everything);

        $new = $this->service()->issueToken($this->superAdminUser());
        $this->assertSame(1, VendorUsageToken::query()->active()->count());
        $this->feed('/api/vendor-usage/v1/key', $old)->assertUnauthorized();
        $this->feed('/api/vendor-usage/v1/key', $new)->assertOk();

        $this->service()->revokeToken($this->superAdminUser());
        $this->feed('/api/vendor-usage/v1/key', $new)->assertUnauthorized();
    }

    public function test_the_csv_is_signed_and_its_signature_breaks_when_one_byte_changes(): void
    {
        $this->release('2026-12-01 09:00', '25000.00');
        $charge = $this->registration('2026-12-03 09:00', '12000.00');
        $this->reversal($charge, '2026-12-04 09:00');
        $token = $this->feedOn();
        $this->travelTo(Carbon::parse('2027-01-01 00:00:00', 'Asia/Manila'));

        $file = app(VendorUsageCsv::class)->build('2026-12', $this->superAdminUser());
        $this->assertSame('vendora-usage-mcc.lendyph.com-2026-12.csv', $file['filename']);

        $csv = (string) $file['csv'];
        $lines = explode("\n", rtrim($csv, "\n"));
        $this->assertSame(VendorUsageCsv::HEADER, $lines[0]);
        $this->assertCount(5, $lines);

        $refs = array_column($this->feed('/api/vendor-usage/v1/events', $token)->json('data'), 'ref');
        $this->assertSame($refs[0].',new_release,charge,2026-12-01T09:00:00+08:00,', $lines[1], 'principal is empty while sharing is off');

        $key = $this->feed('/api/vendor-usage/v1/key', $token)->json();
        [, , $host, $month, $fingerprint, $signature] = explode(',', $lines[4]);
        $body = substr($csv, 0, strrpos(rtrim($csv, "\n"), "\n") + 1);
        $publicKey = base64_decode($key['public_key'], true);
        $verifies = fn (string $host, string $month, string $body): bool => sodium_crypto_sign_verify_detached(
            base64_decode($signature, true),
            VendorUsageCsv::signedBytes($host, $month, $fingerprint, $body),
            $publicKey,
        );

        $this->assertTrue($verifies($host, $month, $body));
        $tampered = $body;
        $tampered[10] = $tampered[10] === 'a' ? 'b' : 'a';
        $this->assertFalse($verifies($host, $month, $tampered));
        $this->assertFalse($verifies($host, '2026-11', $body), 'relabelled as another month');
        $this->assertFalse($verifies('tnhs.lendyph.com', $month, $body), 'relabelled as another site');
    }

    public function test_the_csv_waits_for_the_sites_keys_and_for_the_month_to_end(): void
    {
        try {
            app(VendorUsageCsv::class)->build('2026-11', $this->superAdminUser());
            $this->fail('a site with no keys signs nothing');
        } catch (HttpResponseException $refused) {
            $this->assertSame(409, $refused->getResponse()->getStatusCode());
        }

        $this->feedOn();
        $this->travelTo(Carbon::parse('2026-12-31 23:59:59', 'Asia/Manila'));

        $this->expectException(ValidationException::class);
        app(VendorUsageCsv::class)->build('2026-12', $this->superAdminUser());
    }

    public function test_making_a_missing_signing_pair_keeps_the_stored_reference_secret(): void
    {
        $this->feedOn();
        $setting = VendorUsageSetting::current();
        $secret = $setting->hmac_secret;
        $setting->forceFill(['signing_secret_key' => null, 'signing_public_key' => null])->save();

        $this->service()->issueToken($this->superAdminUser());
        $description = (string) AuditLog::query()->where('action', 'vendor_usage_token_issued')->latest('id')->value('description');
        $this->assertStringEndsWith("; the site's signing key pair made.", $description);
        $this->assertSame($secret, VendorUsageSetting::current()->hmac_secret);
        $this->assertTrue(VendorUsageSetting::current()->hasKeys());
    }
}
