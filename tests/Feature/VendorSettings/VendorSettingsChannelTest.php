<?php

namespace Tests\Feature\VendorSettings;

use App\Http\Middleware\VendorSettings\EnsureVendorSettingsToken;
use App\Models\AuditLog;
use App\Models\VendorSettingsLink;
use App\Models\VendorSettingsToken;
use App\Providers\VendorSettingsServiceProvider;
use App\Services\AuditLogService;
use App\Services\MenuVisibility\MenuModules;
use App\Services\Modules\FeatureSwitches;
use App\Services\VendorSettings\VendorSettingsAudit;
use App\Services\VendorSettings\VendorSettingsCatalog;
use App\Services\VendorSettings\VendorSettingsLinks;
use App\Services\VendorUsage\VendorUsageSettings;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The settings channel v1 (contract §2): its switches (404), token (401),
 * allow-list (403) and limiter (429), what it reads and in what order, its
 * version, and one vendor audit row per request.
 */
class VendorSettingsChannelTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_it_answers_404_while_the_code_switch_or_the_site_switch_is_off(): void
    {
        $token = $this->linkOn();

        config(['vendor_settings.enabled' => false]);
        $this->crm('GET', $token)->assertNotFound();
        $this->crm('PATCH', $token, ['version' => 'x'])->assertNotFound();

        config(['vendor_settings.enabled' => true]);
        app(VendorSettingsLinks::class)->update(['enabled' => false], $this->siteSuperAdmin());
        $this->crm('GET', $token)->assertNotFound();
        $this->crm('GET', null)->assertNotFound();
    }

    public function test_a_missing_wrong_revoked_or_usage_token_answers_401_in_words(): void
    {
        $token = $this->linkOn();

        config(['vendor_usage.enabled' => true]);
        $usage = app(VendorUsageSettings::class);
        $usage->update(['enabled' => true], $this->siteSuperAdmin());
        $usageToken = $usage->issueToken($this->siteSuperAdmin());

        foreach ([null, 'vs_'.str_repeat('a', 43), substr($token, 0, -1).'Z', $usageToken, 'not-a-token'] as $bearer) {
            $this->crm('GET', $bearer)->assertUnauthorized()->assertExactJson(['message' => EnsureVendorSettingsToken::REFUSAL]);
        }

        $this->crm('GET', $token)->assertOk();

        app(VendorSettingsLinks::class)->revokeToken($this->siteSuperAdmin());
        $this->crm('GET', $token)->assertUnauthorized();
    }

    public function test_a_token_stops_when_its_issuer_loses_access(): void
    {
        $token = $this->linkOn();
        $this->crm('GET', $token)->assertOk();

        $this->siteSuperAdmin()->forceFill(['status' => 'inactive'])->save();

        $this->crm('GET', $token)->assertUnauthorized();
    }

    public function test_a_settings_token_opens_no_staff_route_and_a_staff_token_opens_no_channel_route(): void
    {
        $token = $this->linkOn();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withToken($token)->getJson('/api/menu-visibility/hidden')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/modules')->assertUnauthorized();

        $this->crm('GET', $this->tokenFor($this->superAdmin()))->assertUnauthorized();
    }

    public function test_an_address_outside_the_allow_list_answers_403_and_never_reads_as_used(): void
    {
        $token = $this->linkOn(['allowed_ips' => ['198.51.100.0/24']]);

        $this->crm('GET', $token, address: '203.0.113.50')->assertForbidden()
            ->assertExactJson(['message' => EnsureVendorSettingsToken::ADDRESS_REFUSAL]);
        $this->assertNull(VendorSettingsToken::query()->active()->first()->last_used_at);

        $this->crm('GET', $token, address: '198.51.100.20')->assertOk();
        $this->assertNotNull(VendorSettingsToken::query()->active()->first()->last_used_at);
    }

    public function test_more_than_30_requests_a_minute_answer_429_in_words(): void
    {
        $token = $this->linkOn();

        for ($i = 0; $i < VendorSettingsServiceProvider::REQUESTS_PER_MINUTE; $i++) {
            $this->crm('GET', $token)->assertOk();
        }

        $this->crm('GET', $token)->assertTooManyRequests()->assertJsonPath('message', VendorSettingsServiceProvider::TOO_MANY);
    }

    public function test_every_request_writes_one_vendor_audit_row_with_its_outcome(): void
    {
        $token = $this->linkOn();

        $this->crm('GET', $token)->assertOk();
        $this->change($token, [['key' => 'menu.nope', 'value' => true]])->assertUnprocessable();

        $rows = AuditLog::query()->where('action', VendorSettingsAudit::REQUEST)->orderBy('id')->get();

        $this->assertSame(
            ['Vendora CRM read the settings (200)', 'Vendora CRM read the settings (200)', 'Vendora CRM sent settings changes (422)'],
            $rows->pluck('description')->all(),
        );
        $this->assertTrue($rows->every(fn (AuditLog $row) => $row->actor_type === AuditLogService::ACTOR_VENDOR && $row->user_id === null));
        $this->assertStringStartsWith('hash:', (string) $rows->first()->ip_address);
        $this->assertSame((new VendorSettingsLink)->getMorphClass(), $rows->first()->auditable_type);
    }

    public function test_get_lists_menus_then_features_then_pages_in_a_stable_order_with_a_version(): void
    {
        config(['cic.enabled' => false, 'linda.enabled' => true, 'loan_origination.enabled' => false, 'existing_loans.enabled' => true]);
        $token = $this->linkOn();

        $first = $this->crm('GET', $token)->assertOk();
        $first->assertJsonStructure([
            'site' => ['host', 'name', 'commit'],
            'version', 'read_at',
            'groups' => [['key', 'label']],
            'settings' => [['key', 'group', 'label', 'parent', 'type', 'value', 'options', 'editable', 'locked_reason']],
        ]);
        $this->assertSame('binhs-coop-staging.lendyph.com', $first->json('site.host'));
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
        $this->assertSame(count($menus) + count($features), array_search('page.branding.organization_name', $keys, true), 'pages come after menus and features');

        $byKey = $this->settingsByKey($first);
        $this->assertSame(['key' => 'menu.linda', 'group' => 'menu', 'label' => 'Linda', 'parent' => null, 'type' => 'boolean', 'value' => true, 'options' => null, 'editable' => true, 'locked_reason' => null], $byKey['menu.linda']);
        $this->assertSame('menu.share_capital', $byKey['menu.share_capital.auto_credit']['parent']);

        $second = $this->crm('GET', $token)->assertOk();
        $this->assertSame($first->json('version'), $second->json('version'));
        $this->assertSame($keys, array_column($second->json('settings'), 'key'));

        $this->hideModules(['gcash']);
        $this->assertNotSame($first->json('version'), $this->versionFor($token), 'a change made on the site itself gives a new version');
        $this->assertFalse($this->settingsByKey($this->crm('GET', $token))['menu.gcash']['value']);
    }

    public function test_the_version_is_the_hash_of_every_listed_key_and_value(): void
    {
        $token = $this->linkOn();
        $body = $this->crm('GET', $token)->assertOk()->json();

        $this->assertSame(VendorSettingsCatalog::version($body['settings']), $body['version']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $body['version']);
    }

    public function test_locked_features_report_their_deploy_value_and_exact_reason(): void
    {
        config(['cic.enabled' => true, 'loan_origination.enabled' => false, 'sms.live_sending_approved' => false, 'cic.test_captures' => true]);
        $byKey = $this->settingsByKey($this->crm('GET', $this->linkOn())->assertOk());

        foreach (FeatureSwitches::LOCKED as $key => $feature) {
            $row = $byKey['feature.'.$key];
            $this->assertFalse($row['editable']);
            $this->assertSame($feature['reason'], $row['locked_reason']);
            $this->assertSame($feature['label'], $row['label']);
        }

        $this->assertTrue($byKey['feature.cic']['value']);
        $this->assertFalse($byKey['feature.loan_origination']['value']);
        $this->assertTrue($byKey['feature.test_codes']['value']);
        $this->assertSame("Needs the lender's CIC provider code, CIC's answers and Arvin's go-ahead.", $byKey['feature.cic']['locked_reason']);
    }

    public function test_pages_never_list_secrets_and_lock_money_approvals_and_messaging_in_words(): void
    {
        $body = $this->crm('GET', $this->linkOn())->assertOk();
        $byKey = $this->settingsByKey($body);
        $keys = array_keys($byKey);

        foreach ($keys as $key) {
            $this->assertDoesNotMatchRegularExpression('/api_key|api_secret|secret|password_hash|token|hmac|signing|private|auth_dummy/i', $key);
        }

        $this->assertStringNotContainsString('vs_', (string) $body->getContent());

        $this->assertSame('Changes money: edit it on the site.', $byKey['page.late_penalty.monthly_from']['locked_reason']);
        $this->assertSame('Changes money: edit it on the site.', $byKey['page.savings.large_transaction_alert']['locked_reason']);
        $this->assertSame('₱500,000.00', $byKey['page.savings.large_transaction_alert']['value']);
        $this->assertSame('Changes who can approve: edit it on the site.', $byKey['page.approval_workflow.normal']['locked_reason']);
        $this->assertSame('summary', $byKey['page.approval_workflow.normal']['type']);
        $this->assertSame('Can message members: edit it on the site.', $byKey['page.reminders.sms_enabled']['locked_reason']);
        $this->assertSame('Can message members: edit it on the site.', $byKey['page.portal.enabled']['locked_reason']);
        $this->assertSame('summary', $byKey['page.reminder_branches.branches']['type']);
        $this->assertNull($byKey['page.reminder_branches.branches']['locked_reason']);
        $this->assertFalse($byKey['page.reminder_branches.branches']['editable']);

        $this->assertTrue($byKey['page.linda.model']['editable']);
        $this->assertSame('choice', $byKey['page.linda.model']['type']);
        $this->assertContains('claude-haiku-5-5', array_column($byKey['page.linda.model']['options'], 'value'));
        $this->assertTrue($byKey['page.dashboard.collection_efficiency_below']['editable']);
        $this->assertSame('decimal', $byKey['page.dashboard.collection_efficiency_below']['type']);
        $this->assertIsString($byKey['page.dashboard.collection_efficiency_below']['value']);
        $this->assertSame('integer', $byKey['page.cda.annual_deadline_days']['type']);
    }
}
