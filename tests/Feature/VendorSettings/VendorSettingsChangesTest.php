<?php

namespace Tests\Feature\VendorSettings;

use App\Http\Controllers\Api\VendorSettingsApiController;
use App\Models\AuditLog;
use App\Models\DashboardSetting;
use App\Models\LindaSetting;
use App\Models\ModuleSwitch;
use App\Models\VendorSettingsIdempotencyKey;
use App\Models\VendorUsageSetting;
use App\Services\AuditLogService;
use App\Services\MenuVisibility\MenuModules;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Modules\FeatureSwitches;
use App\Services\VendorSettings\VendorSettingsAudit;
use App\Services\VendorSettings\VendorSettingsCatalog;
use App\Services\VendorSettings\VendorSettingsChanges;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * PATCH /api/vendor-settings/v1/settings (contract §2 and §8): all or nothing,
 * made as the primary super admin, the version check, every refusal in words,
 * idempotent replays per CRM key, and menus saved exactly as
 * MenuVisibility::save() saves them.
 */
class VendorSettingsChangesTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->linkOn();
        config(['linda.enabled' => true]);
    }

    public function test_a_change_applies_and_answers_the_new_body_with_one_audit_row_in_words(): void
    {
        $response = $this->change([
            ['key' => 'menu.linda', 'value' => false],
            ['key' => 'feature.fee_formulas', 'value' => false],
            ['key' => 'page.linda.model', 'value' => 'claude-sonnet-5-5'],
        ], extra: ['reason' => 'Client asked']);

        $response->assertOk()->assertJsonStructure(['site', 'version', 'read_at', 'groups', 'settings']);
        $byKey = $this->settingsByKey($response);
        $this->assertFalse($byKey['menu.linda']['value']);
        $this->assertFalse($byKey['feature.fee_formulas']['value']);
        $this->assertSame(['linda'], app(MenuVisibility::class)->hidden());
        $this->assertFalse(app(FeatureSwitches::class)->enabled('fee_formulas'));

        $row = AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->sole();
        $this->assertSame('Changed through Vendora CRM by Arvin Edubas: Linda menu hidden; Fee formulas off; Linda: Model set to Claude Sonnet 5.5', $row->description);
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $row->actor_type);
        $this->assertNull($row->user_id);
        $this->assertSame(['Linda menu' => 'shown', 'Fee formulas' => 'on', 'Linda: Model' => 'Claude Haiku 5.5'], $row->old_values);
        $this->assertSame('hidden', $row->new_values['Linda menu']);
        $this->assertSame('off', $row->new_values['Fee formulas']);
        $this->assertSame('Arvin Edubas', $row->new_values['changed_by'], 'changed_by is a plain name');
        $this->assertSame('Client asked', $row->new_values['reason']);
    }

    public function test_the_optional_valid_id_reads_off_and_vendora_crm_switches_it_on(): void
    {
        $this->assertFalse($this->settingsByKey($this->crm('GET'))['feature.member_valid_id_optional']['value']);

        $response = $this->change([['key' => 'feature.member_valid_id_optional', 'value' => true]])->assertOk();

        $this->assertTrue($this->settingsByKey($response)['feature.member_valid_id_optional']['value']);
        $this->assertTrue(app(FeatureSwitches::class)->enabled('member_valid_id_optional'));
        $this->assertStringContainsString('Valid ID optional for new members on', AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->sole()->description);
    }

    public function test_posting_imported_share_capital_reads_off_and_vendora_crm_switches_it_on(): void
    {
        $setting = $this->settingsByKey($this->crm('GET'))['feature.share_capital_import_journals'] ?? null;
        $this->assertSame(['Imported share capital: post to the books', false], [$setting['label'] ?? null, $setting['value'] ?? null]);

        $response = $this->change([['key' => 'feature.share_capital_import_journals', 'value' => true]])->assertOk();

        $this->assertTrue($this->settingsByKey($response)['feature.share_capital_import_journals']['value']);
        $this->assertTrue(app(FeatureSwitches::class)->enabled('share_capital_import_journals'));
    }

    public function test_the_expenses_module_reads_off_and_vendora_crm_switches_it_on(): void
    {
        $setting = $this->settingsByKey($this->crm('GET'))['feature.expenses_module'] ?? null;
        $this->assertSame(['Expenses module', false], [$setting['label'] ?? null, $setting['value'] ?? null]);
        $this->assertFalse(app(FeatureSwitches::class)->enabled('expenses_module'));

        $response = $this->change([['key' => 'feature.expenses_module', 'value' => true]])->assertOk();

        $this->assertTrue($this->settingsByKey($response)['feature.expenses_module']['value']);
        $this->assertTrue(app(FeatureSwitches::class)->enabled('expenses_module'));
    }

    public function test_changes_are_made_as_the_primary_super_admin(): void
    {
        $this->change([['key' => 'menu.gcash', 'value' => false], ['key' => 'feature.fee_formulas', 'value' => false]])->assertOk();

        $this->assertSame($this->siteSuperAdmin()->id, (int) DB::table('menu_visibility_switches')->where('module_key', 'gcash')->value('updated_by'));
        $this->assertSame($this->siteSuperAdmin()->id, (int) ModuleSwitch::query()->where('key', 'fee_formulas')->value('updated_by'));
    }

    public function test_with_no_active_super_admin_nothing_is_changed(): void
    {
        $version = $this->version();
        DB::table('users')->whereIn('id', DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->where('roles.name', 'super_admin')->pluck('model_id'))->update(['status' => 'inactive']);

        $this->change([['key' => 'menu.linda', 'value' => false]], $version)
            ->assertStatus(503)->assertExactJson(['message' => VendorSettingsApiController::NO_SUPER_ADMIN]);
        $this->assertSame([], app(MenuVisibility::class)->hidden());
    }

    public function test_a_menu_change_is_menu_visibilitys_own_save_same_cache_and_audit_row(): void
    {
        $this->change([['key' => 'menu.gcash', 'value' => false]])->assertOk();

        $this->assertSame(MenuModules::effective(['gcash']), Cache::get(MenuVisibility::CACHE_KEY));
        $menuRow = AuditLog::query()->where('action', MenuVisibility::AUDIT_CHANGED)->sole();
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $menuRow->actor_type, 'filed as the vendor, inside the CRM change');

        $this->asToken($this->tokenFor($this->superAdmin()), 'GET', '/api/menu-visibility/hidden')
            ->assertOk()->assertJsonPath('data.hidden', ['gcash']);
    }

    public function test_a_stale_version_answers_409_with_the_current_one_and_changes_nothing(): void
    {
        $old = $this->version();
        $this->hideModules(['gcash']);
        $current = $this->version();

        $this->change([['key' => 'menu.linda', 'value' => false]], $old)
            ->assertStatus(409)
            ->assertExactJson(['message' => VendorSettingsChanges::STALE, 'version' => $current]);

        $this->assertSame(['gcash'], app(MenuVisibility::class)->hidden());
    }

    public function test_a_save_that_cant_get_the_lock_answers_409_with_the_version(): void
    {
        $version = $this->version();
        $lock = Cache::lock('menu-visibility:save', 30);
        $lock->get();

        try {
            $this->change([['key' => 'menu.linda', 'value' => false]], $version)
                ->assertStatus(409)
                ->assertExactJson(['message' => MenuVisibility::BUSY, 'version' => $version]);
        } finally {
            $lock->release();
        }

        $this->assertSame([], app(MenuVisibility::class)->hidden());
    }

    public function test_one_refused_change_refuses_them_all(): void
    {
        $this->change([
            ['key' => 'menu.linda', 'value' => false],
            ['key' => 'feature.fee_formulas', 'value' => 'off'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['changes.1.value' => 'Choose On or Off.']);

        $this->assertSame([], app(MenuVisibility::class)->hidden());
        $this->assertSame(0, ModuleSwitch::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->count());
    }

    public function test_each_kind_of_refusal_reads_in_words_on_its_change(): void
    {
        config(['linda.open_questions' => false]);

        $response = $this->change([
            ['key' => 'menu.not_a_menu', 'value' => true],
            ['key' => 'feature.cic', 'value' => true],
            ['key' => 'page.late_penalty.monthly_from', 'value' => '2026-01-01'],
            ['key' => 'feature.linda_open_questions', 'value' => true],
            ['key' => 'page.dashboard.approval_wait_days', 'value' => '3'],
            ['key' => 'page.dashboard.collection_efficiency_below', 'value' => 12.5],
            ['key' => 'page.linda.model', 'value' => 'gpt-9'],
            ['key' => 'feature.amla_monitoring', 'value' => false],
            ['key' => 'page.approval_workflow.normal', 'value' => 'x'],
            ['key' => 'page.branding.organization_name', 'value' => 'New name'],
        ])->assertUnprocessable();

        $this->assertSame([
            'changes.0.key' => ["This setting isn't on this site."],
            'changes.1.key' => ["Needs the lender's CIC provider code, CIC's answers and Arvin's go-ahead."],
            'changes.2.key' => ['Changes money: edit it on the site.'],
            'changes.3.value' => ["This site's deploy has it off; it can't be switched on from Vendora CRM."],
            'changes.4.value' => ['Enter a whole number.'],
            'changes.5.value' => ['Enter a number as text, such as "12.50".'],
            'changes.6.value' => ['Choose one of the listed options.'],
            'changes.7.key' => ['AMLA monitoring is decided by the deploy.'],
            'changes.8.key' => ['Changes who can approve: edit it on the site.'],
            'changes.9.key' => ['Can message members: edit it on the site.'],
        ], $response->json('errors'));
    }

    public function test_a_page_value_the_sites_own_rules_refuse_is_refused_in_their_words(): void
    {
        $this->change([['key' => 'page.dashboard.collection_efficiency_below', 'value' => '150']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['changes.0.value']);

        $this->assertNotSame('150.00', (string) DashboardSetting::current()->collection_efficiency_below);
    }

    public function test_a_page_change_saves_through_the_sites_own_service_and_audit(): void
    {
        $this->change([
            ['key' => 'page.linda.model', 'value' => 'claude-sonnet-5-5'],
            ['key' => 'page.dashboard.approval_wait_days', 'value' => 5],
        ])->assertOk();

        $this->assertSame('claude-sonnet-5-5', LindaSetting::query()->value('model'));
        $this->assertSame(5, (int) DashboardSetting::current()->approval_wait_days);

        $linda = AuditLog::query()->where('auditable_type', (new LindaSetting)->getMorphClass())->latest('id')->first();
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $linda->actor_type);
    }

    public function test_the_envelope_is_checked_in_words(): void
    {
        $version = $this->version();

        $this->change([], $version)->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'Send at least one change.']);
        $this->change(array_fill(0, 201, ['key' => 'menu.linda', 'value' => true]), $version)
            ->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'Send at most 200 changes at a time.']);
        $this->crm('PATCH', ['version' => $version, 'changes' => [['key' => 'menu.linda', 'value' => false]]], ['Idempotency-Key' => 'k-1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['actor']);
        $this->change([['key' => 'menu.linda', 'value' => false], ['key' => 'menu.linda', 'value' => true]], $version)
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.1.key' => VendorSettingsChanges::DUPLICATE]);
    }

    public function test_the_actor_name_and_reason_are_plain_text(): void
    {
        $version = $this->version();
        $body = fn (array $actor, ?string $reason = null): array => ['version' => $version, 'changes' => [['key' => 'menu.linda', 'value' => false]], 'actor' => $actor, 'reason' => $reason];

        $this->crm('PATCH', $body(['name' => "Arvin\u{202E}Edubas"]), ['Idempotency-Key' => 'a-1'])->assertUnprocessable()->assertJsonValidationErrors(['actor.name']);
        $this->crm('PATCH', $body(['name' => "Arvin\nEdubas"]), ['Idempotency-Key' => 'a-2'])->assertUnprocessable()->assertJsonValidationErrors(['actor.name']);
        $this->crm('PATCH', $body(['name' => 'Arvin Edubas'], "Asked\u{202E}"), ['Idempotency-Key' => 'a-3'])->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->assertSame([], app(MenuVisibility::class)->hidden());
    }

    public function test_a_missing_idempotency_key_is_refused(): void
    {
        $body = ['version' => $this->version(), 'changes' => [['key' => 'menu.linda', 'value' => false]], 'actor' => ['name' => 'Arvin Edubas']];

        $this->crm('PATCH', $body)->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->crm('PATCH', $body, ['Idempotency-Key' => str_repeat('k', 65)])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertSame([], app(MenuVisibility::class)->hidden());
    }

    public function test_the_same_key_and_body_replay_the_first_answer_and_another_body_is_refused(): void
    {
        $version = $this->version();
        $first = $this->change([['key' => 'menu.linda', 'value' => false]], $version, 'retry-1')->assertOk();

        $replay = $this->change([['key' => 'menu.linda', 'value' => false]], $version, 'retry-1')
            ->assertOk()->assertHeader(VendorSettingsChanges::REPLAY_HEADER, 'true');
        $this->assertSame($first->json('version'), $replay->json('version'));
        $this->assertSame(1, AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->count(), 'a replay writes nothing');
        $this->assertSame(self::KEY_ID, VendorSettingsIdempotencyKey::query()->sole()->key_id);

        $this->change([['key' => 'menu.gcash', 'value' => false]], $version, 'retry-1')
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key' => VendorSettingsChanges::KEY_REUSED]);
        $this->assertSame(['linda'], app(MenuVisibility::class)->hidden());
    }

    public function test_idempotency_keys_compare_byte_for_byte(): void
    {
        $version = $this->version();
        $this->change([['key' => 'menu.linda', 'value' => false]], $version, 'Retry-1')->assertOk();

        $this->change([['key' => 'menu.linda', 'value' => true]], $this->version(), 'retry-1')->assertOk()->assertHeaderMissing(VendorSettingsChanges::REPLAY_HEADER);
        $this->assertSame(['Retry-1', 'retry-1'], VendorSettingsIdempotencyKey::query()->orderBy('id')->pluck('key')->all());
    }

    public function test_the_audit_trail_and_users_menus_can_never_be_hidden(): void
    {
        $this->change([['key' => 'menu.audit_trail', 'value' => false], ['key' => 'menu.users', 'value' => false]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'changes.0.key' => VendorSettingsCatalog::ALWAYS_VISIBLE_REASON,
                'changes.1.key' => VendorSettingsCatalog::ALWAYS_VISIBLE_REASON,
            ]);

        $this->change([['key' => 'menu.audit_trail', 'value' => true]])->assertOk();
        $this->assertSame(0, AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->count(), 'showing a shown menu is a no-op');

        $this->hideModules(['audit_trail', 'gcash']);
        $this->change([['key' => 'menu.audit_trail', 'value' => true]])->assertOk();
        $this->assertSame(['gcash'], app(MenuVisibility::class)->hidden(), 'true restores it');
        $this->assertStringContainsString('Audit Trail menu shown', (string) AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->sole()->description);
    }

    public function test_any_applied_change_restores_a_hidden_always_visible_menu(): void
    {
        foreach ([
            [['key' => 'feature.fee_formulas', 'value' => false]],
            [['key' => 'page.dashboard.approval_wait_days', 'value' => 6]],
            [['key' => 'menu.linda', 'value' => false]],
        ] as $changes) {
            $this->hideModules(['users', 'gcash']);
            $menuRows = AuditLog::query()->where('action', MenuVisibility::AUDIT_CHANGED)->count();

            $this->change($changes)->assertOk();

            $this->assertNotContains('users', app(MenuVisibility::class)->hidden(), json_encode($changes));
            $this->assertContains('gcash', app(MenuVisibility::class)->hidden());
            $this->assertSame($menuRows + 1, AuditLog::query()->where('action', MenuVisibility::AUDIT_CHANGED)->count(), 'Menu Visibility\'s own row records the restore');
            $this->hideModules([]);
            ModuleSwitch::query()->delete();
        }
    }

    public function test_stored_answers_are_kept_30_days(): void
    {
        VendorSettingsIdempotencyKey::query()->create(['key_id' => self::KEY_ID, 'key' => 'old', 'request_hash' => str_repeat('a', 64), 'response_status' => 200, 'response_body' => []]);
        VendorSettingsIdempotencyKey::query()->update(['created_at' => now()->subDays(31)]);

        $this->change([['key' => 'menu.linda', 'value' => false]])->assertOk();

        $this->assertSame([false], VendorSettingsIdempotencyKey::query()->pluck('key')->map(fn ($key) => $key === 'old')->all());
    }

    public function test_a_change_to_the_value_the_site_has_writes_nothing(): void
    {
        config(['linda.open_questions' => false]);

        $this->change([
            ['key' => 'menu.linda', 'value' => true],
            ['key' => 'feature.fee_formulas', 'value' => true],
            ['key' => 'feature.linda_open_questions', 'value' => false],
        ])->assertOk();

        $this->assertSame(0, AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->count());
        $this->assertSame(0, AuditLog::query()->where('action', MenuVisibility::AUDIT_CHANGED)->count());
        $this->assertSame(0, ModuleSwitch::query()->count(), 'switching off a feature its deploy has off writes no row');
    }

    public function test_switching_a_backend_feature_off_and_on_again_within_its_ceiling(): void
    {
        config(['linda.open_questions' => true]);

        $this->change([['key' => 'feature.linda_open_questions', 'value' => false]])->assertOk();
        $this->assertFalse(app(FeatureSwitches::class)->enabled('linda_open_questions'));

        $this->change([['key' => 'feature.linda_open_questions', 'value' => true]])->assertOk();
        $this->assertTrue(app(FeatureSwitches::class)->enabled('linda_open_questions'));
    }

    public function test_the_billing_features_turn_the_usage_feed_through_its_own_save(): void
    {
        config(['vendor_usage.enabled' => true]);

        $this->change([['key' => 'feature.billing_feed', 'value' => true], ['key' => 'feature.billing_amounts', 'value' => true]])->assertOk();

        $setting = VendorUsageSetting::current();
        $this->assertTrue($setting->enabled);
        $this->assertTrue($setting->amounts_shared);
        $this->assertTrue($setting->hasKeys(), 'the feed\'s keys are made on its first switch-on');

        $usageRow = AuditLog::query()->where('action', 'vendor_usage_settings_changed')->sole();
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $usageRow->actor_type);
        $this->assertStringContainsString('Vendora billing feed on; Billing: share loan amounts on', (string) AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->sole()->description);

        config(['vendor_usage.enabled' => false]);
        $this->change([['key' => 'feature.billing_feed', 'value' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.value' => FeatureSwitches::CEILING_OFF]);
    }
}
