<?php

namespace Tests\Feature\VendorSettings;

use App\Http\Middleware\VendorSettings\EnsureVendorSettingsSigned;
use App\Models\AuditLog;
use App\Providers\VendorSettingsServiceProvider;
use App\Services\AuditLogService;
use App\Services\MenuVisibility\MenuModules;
use App\Services\Modules\FeatureSwitches;
use App\Services\VendorSettings\VendorCrmSignature;
use App\Services\VendorSettings\VendorSettingsAudit;
use App\Services\VendorSettings\VendorSettingsCatalog;
use App\Services\VendorUsage\VendorUsageSettings;
use Illuminate\Support\Facades\Log;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The settings channel v1 (contract §2, signed per §8): 404 until the deploy
 * sets it up, every signature failure the one 401, 503 with no shared cache,
 * the limiter (429), what it reads and in what order, its version, and the
 * vendor audit rows.
 */
class VendorSettingsChannelTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->linkOn();
    }

    public function test_a_signed_read_answers(): void
    {
        $this->crm('GET')->assertOk()->assertJsonStructure(['site', 'version', 'read_at', 'groups', 'settings']);
    }

    public function test_it_answers_404_until_the_deploy_sets_it_up(): void
    {
        foreach ([['vendor_settings.enabled' => false], ['vendor_settings.public_keys' => null], ['vendor_settings.public_keys' => 'crm-1:not-a-key']] as $off) {
            $this->linkOn();
            config($off);
            $this->crm('GET')->assertNotFound();
            $this->crm('PATCH', ['version' => 'x'])->assertNotFound();
        }
    }

    public function test_every_signature_failure_answers_the_one_401(): void
    {
        $refusal = ['message' => EnsureVendorSettingsSigned::REFUSAL];
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        $this->crm('GET', sign: false)->assertUnauthorized()->assertExactJson($refusal);
        $this->crm('GET', overrides: ['secret' => $stranger])->assertUnauthorized()->assertExactJson($refusal);
        $this->crm('GET', overrides: ['key' => 'crm-unknown'])->assertUnauthorized()->assertExactJson($refusal);
        $this->crm('GET', overrides: ['timestamp' => now()->subSeconds(301)->getTimestamp()])->assertUnauthorized()->assertExactJson($refusal);
        $this->crm('GET', overrides: ['timestamp' => now()->addSeconds(301)->getTimestamp()])->assertUnauthorized();
        $this->crm('GET', overrides: ['host' => 'tnhs.lendyph.com'])->assertUnauthorized()->assertExactJson($refusal);
        $this->crm('GET', overrides: ['path' => '/api/vendor-settings/v1/other'])->assertUnauthorized();
        $this->crm('GET', overrides: ['nonce' => 'NOT-HEX'])->assertUnauthorized();
        $this->crm('GET', overrides: ['timestamp' => now()->subSeconds(299)->getTimestamp()])->assertOk();
    }

    public function test_a_query_string_is_refused_even_when_the_path_is_signed(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->withHeaders($this->signed('GET', ''))->getJson(self::CHANNEL.'?debug=1')
            ->assertUnauthorized()->assertExactJson(['message' => EnsureVendorSettingsSigned::REFUSAL]);
    }

    public function test_a_nonce_is_remembered_longer_than_the_window_either_side(): void
    {
        $this->assertSame(2 * VendorCrmSignature::WINDOW_SECONDS + 60, VendorCrmSignature::NONCE_SECONDS);
    }

    public function test_a_nonce_is_good_once_and_a_body_change_breaks_the_signature(): void
    {
        $nonce = bin2hex(random_bytes(16));

        $this->crm('GET', overrides: ['nonce' => $nonce])->assertOk();
        $this->crm('GET', overrides: ['nonce' => $nonce])->assertUnauthorized();

        $headers = $this->signed('PATCH', (string) json_encode(['version' => 'a']));
        $this->crm('PATCH', ['version' => 'b'], [...$headers, 'Idempotency-Key' => 'k'], sign: false)->assertUnauthorized();
    }

    public function test_a_forged_request_never_spends_a_nonce(): void
    {
        $nonce = bin2hex(random_bytes(16));
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        $this->crm('GET', overrides: ['nonce' => $nonce, 'secret' => $stranger])->assertUnauthorized();
        $this->crm('GET', overrides: ['nonce' => $nonce])->assertOk();
    }

    public function test_a_signature_opens_no_other_route_and_a_staff_token_opens_no_channel_route(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withHeaders($this->signed('GET', '', ['path' => '/api/modules']))->getJson('/api/modules')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withToken($this->tokenFor($this->superAdmin()))->getJson(self::CHANNEL)->assertUnauthorized();
    }

    public function test_a_signature_valid_refusal_is_audited_once_per_key_and_nonce(): void
    {
        Log::spy();
        $nonce = bin2hex(random_bytes(16));
        $stale = now()->subHour()->getTimestamp();

        $this->crm('GET', overrides: ['nonce' => $nonce, 'timestamp' => $stale])->assertUnauthorized();
        $this->crm('GET', overrides: ['nonce' => $nonce, 'timestamp' => $stale])->assertUnauthorized();
        $this->crm('GET', overrides: ['nonce' => $nonce, 'timestamp' => $stale + 1])->assertUnauthorized();

        $this->assertSame(1, AuditLog::query()->where('action', VendorSettingsAudit::REFUSED)->count(), 'a replayed refusal adds no row');
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $line) => str_contains($line, 'its time was more than 5 minutes off'));

        $this->crm('GET', overrides: ['timestamp' => $stale])->assertUnauthorized();
        $this->assertSame(2, AuditLog::query()->where('action', VendorSettingsAudit::REFUSED)->count(), 'a new nonce is a new refusal');
    }

    public function test_with_no_shared_cache_nothing_is_accepted(): void
    {
        config(['cache.default' => 'array']);

        $this->crm('GET')->assertStatus(503)->assertExactJson(['message' => EnsureVendorSettingsSigned::NO_SHARED_CACHE]);
    }

    public function test_more_than_30_requests_a_minute_answer_429_in_words(): void
    {
        for ($i = 0; $i < VendorSettingsServiceProvider::REQUESTS_PER_MINUTE; $i++) {
            $this->crm('GET')->assertOk();
        }

        $this->crm('GET')->assertTooManyRequests()->assertJsonPath('message', VendorSettingsServiceProvider::TOO_MANY);
    }

    public function test_signed_requests_and_refusals_after_the_signature_are_audited_and_the_rest_only_logged(): void
    {
        Log::spy();
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $nonce = bin2hex(random_bytes(16));
        $this->crm('GET', overrides: ['nonce' => $nonce])->assertOk();
        $this->crm('GET', overrides: ['nonce' => $nonce])->assertUnauthorized();
        $this->crm('GET', overrides: ['timestamp' => now()->subHour()->getTimestamp()])->assertUnauthorized();
        $this->crm('GET', sign: false)->assertUnauthorized();
        $this->crm('GET', overrides: ['key' => 'crm-unknown'])->assertUnauthorized();
        $this->crm('GET', overrides: ['secret' => $stranger, 'timestamp' => now()->subHour()->getTimestamp()])->assertUnauthorized();
        $this->crm('GET', overrides: ['secret' => $stranger])->assertUnauthorized();
        $this->change([['key' => 'menu.nope', 'value' => true]])->assertUnprocessable();
        $this->crm('HEAD')->assertOk();

        $requests = AuditLog::query()->where('action', VendorSettingsAudit::REQUEST)->orderBy('id')->get();
        $this->assertSame(
            ['Vendora CRM read the settings (200)', 'Vendora CRM read the settings (200)', 'Vendora CRM sent settings changes (422)'],
            $requests->pluck('description')->all(),
            'a HEAD is not recorded',
        );
        $this->assertSame(self::KEY_ID, $requests->first()->new_values['key']);

        $refused = AuditLog::query()->where('action', VendorSettingsAudit::REFUSED)->orderBy('id')->get();
        $this->assertSame([
            'A settings request was refused: its nonce was already used within 11 minutes',
            'A settings request was refused: its time was more than 5 minutes off',
        ], $refused->pluck('description')->all(), 'unsigned, unknown-key and forged calls leave no row, stale ones only when signed');

        Log::shouldHaveReceived('warning')->times(3)->withArgs(fn (string $line) => str_starts_with($line, 'Vendora settings channel: a request was refused because '));

        $all = $requests->concat($refused);
        $this->assertTrue($all->every(fn (AuditLog $row) => $row->actor_type === AuditLogService::ACTOR_VENDOR && $row->user_id === null && $row->auditable_type === null));
        $this->assertStringStartsWith('hash:', (string) $all->first()->ip_address);
    }

    public function test_get_lists_menus_then_features_then_pages_in_a_stable_order_with_a_version(): void
    {
        config(['cic.enabled' => false, 'linda.enabled' => true, 'loan_origination.enabled' => false, 'existing_loans.enabled' => true]);

        $first = $this->crm('GET')->assertOk();
        $first->assertJsonStructure([
            'site' => ['host', 'name', 'commit'],
            'version', 'read_at',
            'groups' => [['key', 'label']],
            'settings' => [['key', 'group', 'label', 'parent', 'type', 'value', 'options', 'editable', 'locked_reason']],
        ]);
        $this->assertSame(self::SITE_HOST, $first->json('site.host'));
        $this->assertMatchesRegularExpression('/\+08:00$/', (string) $first->json('read_at'));

        $keys = array_column($first->json('settings'), 'key');
        $menus = array_values(array_filter($keys, fn (string $key) => str_starts_with($key, 'menu.')));
        $expectedMenus = array_values(array_map(
            fn (string $key) => 'menu.'.$key,
            array_filter(MenuModules::keys(), fn (string $key) => ! in_array($key, ['cic', 'loans.origination', 'member_portal'], true)),
        ));
        $this->assertSame($expectedMenus, $menus, 'menus in Menu Visibility order; a module the deploy has off is left out');

        $features = array_values(array_filter($keys, fn (string $key) => str_starts_with($key, 'feature.')));
        $this->assertSame(
            array_map(fn (string $key) => 'feature.'.$key, [...array_keys(FeatureSwitches::EDITABLE), ...array_keys(FeatureSwitches::LOCKED)]),
            $features,
        );

        $groups = array_column($first->json('groups'), 'key');
        $this->assertSame(['menu', 'feature'], array_slice($groups, 0, 2));
        $this->assertSame(
            ['page:branding', 'page:linda', 'page:dashboard', 'page:cda', 'page:cic', 'page:credit_scoring', 'page:late_penalty', 'page:approval_workflow',
                'page:origination', 'page:origination_products', 'page:portal', 'page:reminders', 'page:reminder_branches', 'page:savings', 'page:vendor_usage'],
            array_slice($groups, 2),
        );

        $byKey = $this->settingsByKey($first);
        $this->assertSame(['key' => 'menu.linda', 'group' => 'menu', 'label' => 'Linda', 'parent' => null, 'type' => 'boolean', 'value' => true, 'options' => null, 'editable' => true, 'locked_reason' => null], $byKey['menu.linda']);
        $this->assertSame('menu.share_capital', $byKey['menu.share_capital.auto_credit']['parent']);

        foreach (['menu.audit_trail', 'menu.users'] as $key) {
            $this->assertFalse($byKey[$key]['editable'], $key);
            $this->assertSame('Always visible, so the site can always see what changed and who has access.', $byKey[$key]['locked_reason'], $key);
        }

        $this->assertSame($first->json('version'), $this->version());
        $this->hideModules(['gcash']);
        $this->assertNotSame($first->json('version'), $this->version(), 'a change made on the site itself gives a new version');
    }

    public function test_the_version_is_the_hash_of_every_listed_key_and_value(): void
    {
        $body = $this->crm('GET')->assertOk()->json();

        $this->assertSame(VendorSettingsCatalog::version($body['settings']), $body['version']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $body['version']);
    }

    public function test_locked_features_report_their_deploy_value_and_exact_reason(): void
    {
        config(['cic.enabled' => true, 'loan_origination.enabled' => false, 'sms.live_sending_approved' => false, 'cic.test_captures' => true, 'amla.monitoring_enabled' => true]);
        $byKey = $this->settingsByKey($this->crm('GET')->assertOk());

        foreach (FeatureSwitches::LOCKED as $key => $feature) {
            $row = $byKey['feature.'.$key];
            $this->assertFalse($row['editable']);
            $this->assertSame($feature['reason'], $row['locked_reason']);
            $this->assertSame($feature['label'], $row['label']);
        }

        $this->assertTrue($byKey['feature.cic']['value']);
        $this->assertTrue($byKey['feature.amla_monitoring']['value']);
        $this->assertSame('AMLA monitoring is decided by the deploy.', $byKey['feature.amla_monitoring']['locked_reason']);
        $this->assertFalse($byKey['feature.loan_origination']['value']);
        $this->assertTrue($byKey['feature.test_codes']['value']);
    }

    public function test_the_billing_features_are_editable_within_the_usage_feeds_deploy_switch(): void
    {
        config(['vendor_usage.enabled' => true]);
        app(VendorUsageSettings::class)->update(['enabled' => true], $this->siteSuperAdmin());
        $byKey = $this->settingsByKey($this->crm('GET'));

        $this->assertSame(['Vendora billing feed', true, true], [$byKey['feature.billing_feed']['label'], $byKey['feature.billing_feed']['editable'], $byKey['feature.billing_feed']['value']]);
        $this->assertSame(['Billing: share loan amounts', true, false], [$byKey['feature.billing_amounts']['label'], $byKey['feature.billing_amounts']['editable'], $byKey['feature.billing_amounts']['value']]);

        config(['vendor_usage.enabled' => false]);
        $this->assertFalse($this->settingsByKey($this->crm('GET'))['feature.billing_feed']['value'], 'the deploy switch is its ceiling');
    }

    public function test_pages_never_list_secrets_and_lock_by_the_contracts_rules(): void
    {
        $body = $this->crm('GET')->assertOk();
        $byKey = $this->settingsByKey($body);

        foreach (array_keys($byKey) as $key) {
            $this->assertDoesNotMatchRegularExpression('/api_key|api_secret|secret|password_hash|token|hmac|signing|private|auth_dummy/i', $key);
        }

        $this->assertSame('Changes money: edit it on the site.', $byKey['page.late_penalty.monthly_from']['locked_reason']);
        $this->assertSame('₱500,000.00', $byKey['page.savings.large_transaction_alert']['value']);
        $this->assertSame('Changes who can approve: edit it on the site.', $byKey['page.approval_workflow.normal']['locked_reason']);
        $this->assertSame('Can message members: edit it on the site.', $byKey['page.reminders.sms_enabled']['locked_reason']);

        foreach (['page.branding.organization_name', 'page.branding.organization_address', 'page.branding.organization_contact', 'page.portal.portal_name', 'page.portal.support_contact'] as $key) {
            $this->assertFalse($byKey[$key]['editable'], $key);
            $this->assertSame('Can message members: edit it on the site.', $byKey[$key]['locked_reason'], $key);
        }

        foreach (['session_minutes', 'idle_minutes', 'max_login_attempts', 'lockout_minutes', 'hard_lock_after', 'password_min_length'] as $name) {
            $this->assertSame('Changes sign-in security: edit it on the site.', $byKey['page.portal.'.$name]['locked_reason'], $name);
        }

        foreach (['draft_expiration_days', 'retention_days'] as $name) {
            $this->assertSame("Deletes applicants' records: edit it on the site.", $byKey['page.origination.'.$name]['locked_reason'], $name);
        }

        $this->assertTrue($byKey['page.linda.model']['editable']);
        $this->assertContains('claude-haiku-5-5', array_column($byKey['page.linda.model']['options'], 'value'));
        $this->assertSame('decimal', $byKey['page.dashboard.collection_efficiency_below']['type']);
        $this->assertSame('integer', $byKey['page.cda.annual_deadline_days']['type']);
    }

    public function test_cic_fields_lock_while_cic_is_off_and_the_reported_ones_always(): void
    {
        config(['cic.enabled' => false]);
        $off = $this->settingsByKey($this->crm('GET'));
        $this->assertFalse($off['page.cic.institution_name']['editable']);
        $this->assertSame('CIC Reporting is off on this site: edit it on the site.', $off['page.cic.contact_email']['locked_reason']);

        config(['cic.enabled' => true]);
        $on = $this->settingsByKey($this->crm('GET'));
        $this->assertTrue($on['page.cic.institution_name']['editable']);

        foreach (['provider_code', 'is_mfi'] as $name) {
            $this->assertFalse($on['page.cic.'.$name]['editable'], $name);
            $this->assertSame('Changes what is reported to CIC: edit it on the site.', $on['page.cic.'.$name]['locked_reason'], $name);
        }
    }

    public function test_the_signed_message_is_the_contracts(): void
    {
        $this->assertSame(
            "vendora-settings-v1\nPATCH\nmcc.lendyph.com\n/api/vendor-settings/v1/settings\n1765500000\n00112233445566778899aabbccddeeff\n".hash('sha256', '{"a":1}'),
            VendorCrmSignature::message('patch', 'mcc.lendyph.com', '/api/vendor-settings/v1/settings', '1765500000', '00112233445566778899aabbccddeeff', '{"a":1}'),
        );

        config(['vendor_settings.public_keys' => ' crm-a:'.base64_encode(str_repeat('a', 32)).', bad entry ,crm-b:'.base64_encode('short')]);
        $this->assertSame(['crm-a'], array_keys(VendorCrmSignature::keys()), 'only well-formed 32-byte keys are trusted');
    }
}
