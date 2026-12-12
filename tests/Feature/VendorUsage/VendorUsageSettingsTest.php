<?php

namespace Tests\Feature\VendorUsage;

use App\Http\Controllers\Api\VendorUsageSettingsController;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\VendorUsageSetting;
use App\Models\VendorUsageToken;
use App\Services\VendorUsage\VendorUsageCsv;
use App\Services\VendorUsage\VendorUsageKeys;
use App\Services\VendorUsage\VendorUsageSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Settings → Vendora Billing Link (CRM sales wave S4, contract B): super_admin
 * only, changes behind the administrator override, the token shown once and
 * stored hashed, rotation, the allow-list's rules, the pull log, the billed
 * events with the site's own loan numbers, and the signed monthly CSV.
 */
class VendorUsageSettingsTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorUsageTestHelpers;

    private const BASE = '/api/settings/vendor-usage';

    private string $staffToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        // The override counts tries in the database, as the deployments do.
        config(['cache.default' => 'database', 'vendor_usage.enabled' => true, 'vendor_usage.site_host' => 'mcc.lendyph.com']);
        $this->setUpOverrideHash();
        $this->staffToken = $this->tokenFor($this->superAdmin());
    }

    private function asStaff(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->asToken($this->staffToken, $method, $uri, $data);
    }

    private function openOverrideForStaff(): void
    {
        $this->openOverride($this->staffToken)->assertOk();
    }

    public function test_every_route_answers_404_while_the_code_switch_is_off(): void
    {
        config(['vendor_usage.enabled' => false]);
        $this->openOverrideForStaff();

        foreach ([['GET', ''], ['PATCH', ''], ['POST', '/token'], ['DELETE', '/token'], ['GET', '/pulls'], ['GET', '/billed-events?month=2026-12'], ['GET', '/export?month=2026-12']] as [$method, $path]) {
            $this->asStaff($method, self::BASE.$path, ['enabled' => true])->assertNotFound();
        }

        $this->assertNull(VendorUsageSetting::peek());
    }

    public function test_only_super_admin_holds_the_permission_and_others_are_refused_in_words(): void
    {
        $this->assertTrue(Role::findByName('super_admin', 'web')->hasPermissionTo('vendor_usage:manage'));
        $this->assertFalse(Role::findByName('admin', 'web')->hasPermissionTo('vendor_usage:manage'));

        $adminToken = $this->tokenFor($this->staffWithRole('admin'));

        foreach ([['GET', ''], ['PATCH', ''], ['POST', '/token'], ['GET', '/pulls'], ['GET', '/billed-events?month=2026-12'], ['GET', '/export?month=2026-12']] as [$method, $path]) {
            $this->asToken($adminToken, $method, self::BASE.$path, ['enabled' => true])
                ->assertForbidden()
                ->assertJsonPath('message', VendorUsageSettingsController::NO_ACCESS);
        }

        $this->assertFalse((bool) VendorUsageSetting::peek()?->enabled);
    }

    public function test_changes_need_the_administrator_override_and_reads_do_not(): void
    {
        $refusal = ['code' => 'override_required', 'message' => 'Enter the administrator password to change the Vendora Billing Link.'];

        $this->asStaff('PATCH', self::BASE, ['enabled' => true])->assertForbidden()->assertExactJson($refusal);
        $this->asStaff('POST', self::BASE.'/token')->assertForbidden()->assertExactJson($refusal);
        $this->asStaff('DELETE', self::BASE.'/token')->assertForbidden()->assertExactJson($refusal);

        $this->asStaff('GET', self::BASE)->assertOk()->assertJsonPath('data.override_open', false)->assertJsonPath('data.override_expires_at', null);
        $this->asStaff('GET', self::BASE.'/pulls')->assertOk();
        $this->assertSame(0, VendorUsageToken::query()->count());

        $this->openOverrideForStaff();
        $this->asStaff('GET', self::BASE)->assertOk()->assertJsonPath('data.override_open', true);
        $this->assertNotNull($this->asStaff('GET', self::BASE)->json('data.override_expires_at'));
        $this->asStaff('PATCH', self::BASE, ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
    }

    public function test_the_override_opened_for_the_billing_link_is_audited_without_naming_menu_visibility(): void
    {
        $this->freezeSecond();

        $this->openOverrideForStaff();
        $this->asStaff('PATCH', self::BASE, ['enabled' => true])->assertOk();

        $expiresAt = now()->addMinutes(15);
        $row = AuditLog::query()->where('action', 'menu_visibility_override_granted')->sole();
        $this->assertSame($this->superAdmin()->id, $row->user_id);
        $this->assertSame('Administrator override granted until '.$expiresAt->format('M j, Y, g:i A'), $row->description);
        $this->assertStringNotContainsString('Menu Visibility', $row->description);
    }

    public function test_turning_the_feed_on_makes_the_keys_once_and_is_audited_in_words(): void
    {
        $this->openOverrideForStaff();

        $settings = $this->asStaff('PATCH', self::BASE, ['enabled' => true])->assertOk()->json('data');

        $this->assertSame(
            ['enabled', 'amounts_shared', 'allowed_ips', 'token', 'public_key_fingerprint', 'feed_url', 'override_open', 'override_expires_at', 'first_event_at'],
            array_keys($settings),
        );
        $this->assertTrue($settings['enabled']);
        $this->assertFalse($settings['amounts_shared']);
        $this->assertSame([], $settings['allowed_ips']);
        $this->assertNull($settings['token']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $settings['public_key_fingerprint']);
        $this->assertSame('https://api.mcc.lendyph.com/api/vendor-usage/v1', $settings['feed_url']);

        $setting = VendorUsageSetting::current();
        $secret = $setting->hmac_secret;
        $public = $setting->signing_public_key;
        $this->assertNotNull($setting->first_enabled_at);
        $raw = (array) DB::table('vendor_usage_settings')->first();
        $this->assertNotSame($secret, $raw['hmac_secret'], 'the secret is stored encrypted');
        $this->assertStringNotContainsString((string) $secret, json_encode($setting->toArray(), JSON_THROW_ON_ERROR));

        $row = AuditLog::query()->where('action', 'vendor_usage_settings_changed')->sole();
        $this->assertSame("Vendora Billing Link changed: the usage feed turned on; the site's reference secret and signing key pair made.", $row->description);
        $this->assertSame($this->superAdmin()->id, $row->user_id);

        $this->asStaff('PATCH', self::BASE, ['enabled' => false])->assertOk();
        $this->asStaff('PATCH', self::BASE, ['enabled' => true, 'amounts_shared' => true])->assertOk()->assertJsonPath('data.amounts_shared', true);
        $this->asStaff('PATCH', self::BASE, ['enabled' => true])->assertOk();

        $this->assertSame($secret, VendorUsageSetting::current()->hmac_secret);
        $this->assertSame($public, VendorUsageSetting::current()->signing_public_key);
        $this->assertSame([
            "Vendora Billing Link changed: the usage feed turned on; the site's reference secret and signing key pair made.",
            'Vendora Billing Link changed: the usage feed turned off.',
            'Vendora Billing Link changed: the usage feed turned on; loan amounts shared with Vendora.',
        ], AuditLog::query()->where('action', 'vendor_usage_settings_changed')->orderBy('id')->pluck('description')->all());
    }

    public function test_the_allow_list_takes_addresses_and_ranges_only_and_at_most_20(): void
    {
        $this->openOverrideForStaff();

        $this->asStaff('PATCH', self::BASE, ['allowed_ips' => ['203.0.113.10', ' 198.51.100.0/24 ', '2001:DB8::/32']])
            ->assertOk()
            ->assertJsonPath('data.allowed_ips', ['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']);

        foreach (['example.com', '203.0.113.300', '10.0.0.0/33', '2001:db8::/129', ''] as $bad) {
            $this->asStaff('PATCH', self::BASE, ['allowed_ips' => [$bad]])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['allowed_ips.0']);
        }

        $this->asStaff('PATCH', self::BASE, ['allowed_ips' => array_map(fn (int $i) => "203.0.113.{$i}", range(1, 21))])
            ->assertUnprocessable()
            ->assertJsonPath('errors.allowed_ips.0', 'List at most 20 allowed addresses.');
        $this->asStaff('PATCH', self::BASE, ['allowed_ips' => ['203.0.113.1', '203.0.113.1']])->assertUnprocessable();
        $this->asStaff('PATCH', self::BASE, ['enabled' => 'yes please'])->assertUnprocessable()->assertJsonValidationErrors(['enabled']);

        $this->asStaff('PATCH', self::BASE, ['allowed_ips' => []])->assertOk()->assertJsonPath('data.allowed_ips', []);
        $this->assertSame(
            'Vendora Billing Link changed: the allowed addresses cleared, so any address may read the feed.',
            AuditLog::query()->where('action', 'vendor_usage_settings_changed')->latest('id')->value('description'),
        );
    }

    public function test_the_token_is_shown_once_and_stored_only_as_its_hash(): void
    {
        $this->openOverrideForStaff();

        $issued = $this->asStaff('POST', self::BASE.'/token')->assertOk();
        $token = $issued->json('data.token');

        $this->assertMatchesRegularExpression('/^vu_[A-Za-z0-9_-]{43}$/', $token);
        $this->assertSame(substr($token, 0, 7), $issued->json('data.settings.token.prefix'));
        $this->assertTrue($issued->json('data.settings.token.active'));
        $this->assertSame($this->superAdmin()->full_name, $issued->json('data.settings.token.issued_by'));
        $this->assertNotNull($issued->json('data.settings.public_key_fingerprint'), 'the first token makes the keys');

        $row = VendorUsageToken::query()->sole();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $everything = json_encode([
            DB::table('vendor_usage_tokens')->get(),
            DB::table('vendor_usage_settings')->get(),
            AuditLog::query()->get(),
        ], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($token, $everything);
        $this->assertStringNotContainsString(substr($token, 3), $everything);

        $this->assertStringNotContainsString($token, (string) $this->asStaff('GET', self::BASE)->getContent());
        $this->assertSame(
            sprintf("Vendora Billing Link token %s issued; the site's reference secret and signing key pair made.", $row->prefix),
            AuditLog::query()->where('action', 'vendor_usage_token_issued')->sole()->description,
        );
    }

    public function test_rotating_revokes_the_old_token_and_revoking_ends_it(): void
    {
        $this->openOverrideForStaff();
        $this->asStaff('PATCH', self::BASE, ['enabled' => true])->assertOk();
        $old = $this->asStaff('POST', self::BASE.'/token')->json('data.token');
        $new = $this->asStaff('POST', self::BASE.'/token')->json('data.token');

        $this->assertSame(1, VendorUsageToken::query()->active()->count());
        $this->feed('/api/vendor-usage/v1/key', $old)->assertUnauthorized();
        $this->feed('/api/vendor-usage/v1/key', $new)->assertOk();
        $this->assertSame(
            sprintf('Vendora Billing Link token %s issued; %s revoked.', substr($new, 0, 7), substr($old, 0, 7)),
            AuditLog::query()->where('action', 'vendor_usage_token_issued')->latest('id')->value('description'),
        );

        $settings = $this->asStaff('DELETE', self::BASE.'/token')->assertOk()->json('data');
        $this->assertFalse($settings['token']['active']);
        $this->feed('/api/vendor-usage/v1/key', $new)->assertUnauthorized();
        $this->assertSame(
            sprintf('Vendora Billing Link token %s revoked.', substr($new, 0, 7)),
            AuditLog::query()->where('action', 'vendor_usage_token_revoked')->sole()->description,
        );

        $this->asStaff('DELETE', self::BASE.'/token')->assertConflict()->assertExactJson(['message' => 'There is no active usage token to revoke.']);
    }

    public function test_the_pull_log_lists_feed_reads_newest_first(): void
    {
        $this->release('2026-12-01 09:00');
        $token = $this->feedOn();
        $this->feed('/api/vendor-usage/v1/key', $token)->assertOk();
        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-01&to=2026-12-31', $token)->assertOk();

        $pulls = $this->asStaff('GET', self::BASE.'/pulls?per_page=500')->assertOk();

        $this->assertSame(['data', 'links', 'meta'], array_keys($pulls->json()));
        $this->assertSame(100, $pulls->json('meta.per_page'));
        $this->assertSame(['id', 'at', 'endpoint', 'count', 'window_from', 'window_to', 'description'], array_keys($pulls->json('data.0')));
        $this->assertSame(['daily-totals', 'key'], array_column($pulls->json('data'), 'endpoint'));
        $this->assertSame(1, $pulls->json('data.0.count'));
        $this->assertSame('2026-12-01', $pulls->json('data.0.window_from'));
        $this->assertNull($pulls->json('data.1.count'));
        $this->assertSame('Vendora usage key read', $pulls->json('data.1.description'));
    }

    public function test_billed_events_show_the_sites_own_numbers_refs_and_counts(): void
    {
        $source = $this->release('2026-12-01 09:00', '25000.00');
        $this->release('2026-12-02 09:00', '30000.00', $source->loan);
        $charge = $this->registration('2026-12-03 09:00', '12000.00');
        $this->reversal($charge, '2026-12-04 09:00');
        $this->release('2026-11-30 09:00');
        $this->feedOn();

        $response = $this->asStaff('GET', self::BASE.'/billed-events?month=2026-12')->assertOk();

        $this->assertSame(4, $response->json('meta.total'));
        $this->assertSame([
            'new_release' => ['charge' => 1, 'reversal' => 0],
            'restructure_release' => ['charge' => 1, 'reversal' => 0],
            'existing_loan_registration' => ['charge' => 1, 'reversal' => 1],
        ], $response->json('meta.counts'));

        $first = $response->json('data.0');
        $this->assertSame(['id', 'occurred_at', 'kind', 'entry', 'loan_id', 'loan_display_number', 'ref', 'principal'], array_keys($first));
        $this->assertSame($source->id, $first['id']);
        $this->assertSame('2026-12-01T09:00:00+08:00', $first['occurred_at']);
        $this->assertSame($source->loan->fresh()->displayNumber(), $first['loan_display_number']);
        $this->assertSame($this->ref($source), $first['ref']);
        $this->assertSame('25000.00', $first['principal'], 'the site sees its own principal while sharing is off');
        $this->assertSame($response->json('data.2.ref'), $response->json('data.3.ref'));

        // The feed's records carry the same refs.
        $feedRefs = array_column($this->feed('/api/vendor-usage/v1/events?since='.urlencode('2026-12-01T00:00:00+08:00'), $this->freshToken())->json('data'), 'ref');
        $this->assertSame(array_column($response->json('data'), 'ref'), $feedRefs);

        $this->asStaff('GET', self::BASE.'/billed-events?month=2026-13')->assertUnprocessable()
            ->assertJsonPath('errors.month.0', 'Choose a month as YYYY-MM, for example 2026-12.');
        $this->asStaff('GET', self::BASE.'/billed-events')->assertUnprocessable()->assertJsonValidationErrors(['month']);
    }

    public function test_the_csv_is_signed_and_its_signature_breaks_when_one_byte_changes(): void
    {
        $this->release('2026-12-01 09:00', '25000.00');
        $charge = $this->registration('2026-12-03 09:00', '12000.00');
        $this->reversal($charge, '2026-12-04 09:00');
        $token = $this->feedOn();
        $this->afterDecember();

        $download = $this->asStaff('GET', self::BASE.'/export?month=2026-12')->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $download->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="vendora-usage-mcc.lendyph.com-2026-12.csv"', $download->headers->get('Content-Disposition'));

        $csv = (string) $download->getContent();
        $lines = explode("\n", rtrim($csv, "\n"));
        $this->assertSame('ref,kind,entry,occurred_at,principal', $lines[0]);
        $this->assertCount(5, $lines);

        $refs = array_column($this->feed('/api/vendor-usage/v1/events', $token)->json('data'), 'ref');
        $this->assertSame($refs[0].',new_release,charge,2026-12-01T09:00:00+08:00,', $lines[1], 'principal is empty while sharing is off');
        $this->assertSame($refs[2].',existing_loan_registration,reversal,2026-12-04T09:00:00+08:00,', $lines[3]);

        $key = $this->feed('/api/vendor-usage/v1/key', $token)->json();
        [$tag, $algorithm, $host, $month, $fingerprint, $signature] = explode(',', $lines[4]);
        $this->assertSame(['#signature', 'ed25519', 'mcc.lendyph.com', '2026-12', $key['fingerprint']], [$tag, $algorithm, $host, $month, $fingerprint]);

        // The CRM's check: the label binding host, month and fingerprint, then
        // every byte before the signature line.
        $body = substr($csv, 0, strrpos(rtrim($csv, "\n"), "\n") + 1);
        $publicKey = base64_decode($key['public_key'], true);
        $verifies = fn (string $host, string $month, string $fingerprint, string $body): bool => sodium_crypto_sign_verify_detached(
            base64_decode($signature, true),
            "vendora-usage-csv:v1\n{$host}\n{$month}\n{$fingerprint}\n".$body,
            $publicKey,
        );
        $this->assertTrue($verifies($host, $month, $fingerprint, $body));
        $this->assertFalse(sodium_crypto_sign_verify_detached(base64_decode($signature, true), $body, $publicKey), 'the body alone is not what is signed');

        $tampered = $body;
        $tampered[10] = $tampered[10] === 'a' ? 'b' : 'a';
        $this->assertFalse($verifies($host, $month, $fingerprint, $tampered));
        $this->assertFalse($verifies($host, '2026-11', $fingerprint, $body), 'relabelled as another month');
        $this->assertFalse($verifies('tnhs.lendyph.com', $month, $fingerprint, $body), 'relabelled as another site');
        $this->assertFalse($verifies($host, $month, str_repeat('0', 16), $body), 'relabelled with another key');

        $this->assertSame(
            sprintf('Vendora usage for December 2026 downloaded: 3 events, signed with key %s.', $key['fingerprint']),
            AuditLog::query()->where('action', 'vendor_usage_exported')->sole()->description,
        );

        app(VendorUsageSettings::class)->update(['amounts_shared' => true], $this->superAdminUser());
        $shared = explode("\n", (string) $this->asStaff('GET', self::BASE.'/export?month=2026-12')->getContent());
        $this->assertStringEndsWith(',25000.00', $shared[1]);
    }

    public function test_the_csv_waits_for_the_sites_keys(): void
    {
        $this->asStaff('GET', self::BASE.'/export?month=2026-11')->assertConflict()
            ->assertJsonPath('message', VendorUsageCsv::NO_KEYS);
        $this->asStaff('GET', self::BASE.'/export?month=12-2026')->assertUnprocessable()->assertJsonValidationErrors(['month']);
    }

    /** January 1, 2027, the moment December 2026 has ended in Manila, with a sign-in made then. */
    private function afterDecember(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 00:00:00', 'Asia/Manila'));
        $this->staffToken = $this->tokenFor($this->superAdmin());
    }

    private function freshToken(): string
    {
        return app(VendorUsageSettings::class)->issueToken($this->superAdminUser());
    }

    public function test_an_empty_months_file_cannot_pass_for_another_month(): void
    {
        $this->feedOn();

        $november = (string) $this->asStaff('GET', self::BASE.'/export?month=2026-11')->assertOk()->getContent();
        $october = (string) $this->asStaff('GET', self::BASE.'/export?month=2026-10')->assertOk()->getContent();
        [$novemberBody, $novemberLine] = explode("\n", rtrim($november, "\n"), 2);
        [$octoberBody] = explode("\n", rtrim($october, "\n"), 2);
        $this->assertSame($novemberBody, $octoberBody, 'both months hold only the header');

        $parts = explode(',', $novemberLine);
        $publicKey = base64_decode((string) VendorUsageSetting::current()->signing_public_key, true);
        $signature = base64_decode($parts[5], true);

        $this->assertTrue(sodium_crypto_sign_verify_detached($signature, VendorUsageCsv::signedBytes($parts[2], '2026-11', $parts[4], $novemberBody."\n"), $publicKey));
        $this->assertFalse(sodium_crypto_sign_verify_detached($signature, VendorUsageCsv::signedBytes($parts[2], '2026-10', $parts[4], $novemberBody."\n"), $publicKey));
    }

    public function test_the_routes_also_need_access_to_every_branch(): void
    {
        $user = $this->staffWithRole('loan_officer');
        $user->givePermissionTo('vendor_usage:manage');
        $this->assertTrue($user->fresh()->can('vendor_usage:manage'), 'the refusal comes from branches:view_all');
        $this->assertFalse($user->fresh()->can('branches:view_all'));
        $token = $this->tokenFor($user->fresh());

        foreach ([['GET', ''], ['PATCH', ''], ['GET', '/pulls'], ['GET', '/billed-events?month=2026-12'], ['GET', '/export?month=2026-11'], ['POST', '/token'], ['DELETE', '/token']] as [$method, $path]) {
            $this->asToken($token, $method, self::BASE.$path, $method === 'PATCH' ? ['enabled' => true] : [])
                ->assertForbidden()
                ->assertJsonPath('message', "You don't have access to the Vendora Billing Link: it needs the permission to manage it and access to every branch.");
        }

        $this->assertSame(0, VendorUsageToken::query()->count());
        $this->assertFalse((bool) VendorUsageSetting::peek()?->enabled);
    }

    public function test_the_csv_is_only_signed_for_a_month_that_has_ended_in_manila(): void
    {
        $this->feedOn();
        $this->travelTo(Carbon::parse('2026-12-31 23:59:59', 'Asia/Manila'));
        $this->staffToken = $this->tokenFor($this->superAdmin());

        $this->asStaff('GET', self::BASE.'/export?month=2026-12')
            ->assertUnprocessable()
            ->assertJsonPath('errors.month.0', 'Usage for December 2026 can be downloaded once the month has ended, from January 1, 2027.');
        $this->asStaff('GET', self::BASE.'/export?month=2027-03')
            ->assertUnprocessable()
            ->assertJsonPath('errors.month.0', 'Usage for March 2027 can be downloaded once the month has ended, from April 1, 2027.');
        $this->asStaff('GET', self::BASE.'/export?month=2026-11')->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'vendor_usage_exported')->count(), 'a refused month writes no row');

        $this->afterDecember();
        $this->asStaff('GET', self::BASE.'/export?month=2026-12')->assertOk();
        $this->asStaff('GET', self::BASE.'/export?month=2027-01')->assertUnprocessable()->assertJsonValidationErrors(['month']);
    }

    public function test_the_token_reveal_is_never_cached(): void
    {
        $this->openOverrideForStaff();

        $response = $this->asStaff('POST', self::BASE.'/token')->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_making_a_missing_signing_pair_keeps_the_stored_reference_secret(): void
    {
        $this->feedOn();
        $setting = VendorUsageSetting::current();
        $secret = $setting->hmac_secret;
        $setting->forceFill(['signing_secret_key' => null, 'signing_public_key' => null])->save();

        $setting = VendorUsageSetting::current();
        $this->assertFalse($setting->hasKeys());
        VendorUsageKeys::ensure($setting);
        $setting->save();

        $setting = VendorUsageSetting::current();
        $this->assertSame($secret, $setting->hmac_secret);
        $this->assertTrue($setting->hasKeys());

        // Through a token issue, the audit row names only the key it made.
        $setting->forceFill(['signing_secret_key' => null, 'signing_public_key' => null])->save();
        $this->freshToken();
        $description = (string) AuditLog::query()->where('action', 'vendor_usage_token_issued')->latest('id')->value('description');
        $this->assertStringEndsWith("; the site's signing key pair made.", $description);
        $this->assertStringNotContainsString('reference secret', $description);
        $setting = VendorUsageSetting::current();
        $this->assertSame($secret, $setting->hmac_secret);

        // And the other way round: a missing secret is made without touching the pair.
        $public = $setting->signing_public_key;
        $setting->forceFill(['hmac_secret' => null])->save();
        VendorUsageKeys::ensure($setting);
        $this->assertSame($public, $setting->signing_public_key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $setting->hmac_secret);
    }
}
