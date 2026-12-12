<?php

namespace Tests\Feature\VendorSettings;

use App\Models\AuditLog;
use App\Models\DashboardSetting;
use App\Models\LindaSetting;
use App\Models\ModuleSwitch;
use App\Services\AuditLogService;
use App\Services\MenuVisibility\MenuModules;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Modules\FeatureSwitches;
use App\Services\VendorSettings\VendorSettingsAudit;
use App\Services\VendorSettings\VendorSettingsChanges;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * PATCH /api/vendor-settings/v1/settings (contract §2): all or nothing, the
 * version check, every refusal in words, idempotent replays, and menus saved
 * exactly as the site's own Menu Visibility page saves them.
 */
class VendorSettingsChangesTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        config(['cache.default' => 'database', 'linda.enabled' => true]);
        $this->token = $this->linkOn();
    }

    public function test_a_change_applies_and_answers_the_new_body_with_one_audit_row_in_words(): void
    {
        $response = $this->change($this->token, [
            ['key' => 'menu.linda', 'value' => false],
            ['key' => 'feature.fee_formulas', 'value' => false],
        ], extra: ['reason' => 'Client asked']);

        $response->assertOk()->assertJsonStructure(['site', 'version', 'read_at', 'groups', 'settings']);
        $byKey = $this->settingsByKey($response);
        $this->assertFalse($byKey['menu.linda']['value']);
        $this->assertFalse($byKey['feature.fee_formulas']['value']);
        $this->assertSame(['linda'], app(MenuVisibility::class)->hidden());
        $this->assertFalse(app(FeatureSwitches::class)->enabled('fee_formulas'));

        $row = AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->sole();
        $this->assertSame('Changed through Vendora CRM by Arvin Edubas: Linda menu hidden; Fee formulas off', $row->description);
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $row->actor_type);
        $this->assertNull($row->user_id);
        $this->assertSame(['menu.linda' => 'shown', 'feature.fee_formulas' => 'on'], array_intersect_key((array) $row->old_values, ['menu.linda' => 1, 'feature.fee_formulas' => 1]));
        $this->assertSame('hidden', $row->new_values['menu.linda']);
        $this->assertSame('off', $row->new_values['feature.fee_formulas']);
    }

    public function test_a_menu_change_is_the_sites_own_save_same_cache_and_audit_row(): void
    {
        $this->change($this->token, [['key' => 'menu.gcash', 'value' => false]])->assertOk();

        $this->assertSame(MenuModules::effective(['gcash']), Cache::get(MenuVisibility::CACHE_KEY));

        $menuRow = AuditLog::query()->where('action', MenuVisibility::AUDIT_CHANGED)->sole();
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $menuRow->actor_type, 'filed as the vendor, inside the CRM change');

        // The site's own page then reads the same state.
        $this->asToken($this->tokenFor($this->superAdmin()), 'GET', '/api/menu-visibility/hidden')
            ->assertOk()->assertJsonFragment(['gcash']);
    }

    public function test_a_stale_version_answers_409_with_the_current_one_and_changes_nothing(): void
    {
        $old = $this->versionFor($this->token);
        $this->hideModules(['gcash']);
        $current = $this->versionFor($this->token);

        $this->change($this->token, [['key' => 'menu.linda', 'value' => false]], version: $old)
            ->assertStatus(409)
            ->assertExactJson(['message' => VendorSettingsChanges::STALE, 'version' => $current]);

        $this->assertSame(['gcash'], app(MenuVisibility::class)->hidden());
    }

    public function test_one_refused_change_refuses_them_all(): void
    {
        $this->change($this->token, [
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

        $response = $this->change($this->token, [
            ['key' => 'menu.not_a_menu', 'value' => true],
            ['key' => 'feature.cic', 'value' => true],
            ['key' => 'page.late_penalty.monthly_from', 'value' => '2026-01-01'],
            ['key' => 'feature.linda_open_questions', 'value' => true],
            ['key' => 'page.dashboard.approval_wait_days', 'value' => '3'],
            ['key' => 'page.dashboard.collection_efficiency_below', 'value' => 12.5],
            ['key' => 'page.linda.model', 'value' => 'gpt-9'],
            ['key' => 'page.branding.organization_name', 'value' => str_repeat('a', 256)],
            ['key' => 'page.approval_workflow.normal', 'value' => 'x'],
        ])->assertUnprocessable();

        $this->assertSame([
            'changes.0.key' => ["This setting isn't on this site."],
            'changes.1.key' => ["Needs the lender's CIC provider code, CIC's answers and Arvin's go-ahead."],
            'changes.2.key' => ['Changes money: edit it on the site.'],
            'changes.3.value' => ["This site's deploy has it off; it can't be switched on from Vendora CRM."],
            'changes.4.value' => ['Enter a whole number.'],
            'changes.5.value' => ['Enter a number as text, such as "12.50".'],
            'changes.6.value' => ['Choose one of the listed options.'],
            'changes.7.value' => ['Enter text of up to 255 characters.'],
            'changes.8.key' => ['Changes who can approve: edit it on the site.'],
        ], $response->json('errors'));
    }

    public function test_a_page_value_the_sites_own_rules_refuse_is_refused_in_their_words(): void
    {
        $this->change($this->token, [['key' => 'page.dashboard.collection_efficiency_below', 'value' => '150']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['changes.0.value']);

        $this->assertNotSame('150.00', (string) DashboardSetting::current()->collection_efficiency_below);
    }

    public function test_a_page_change_saves_through_the_sites_own_service_and_audit(): void
    {
        $this->change($this->token, [
            ['key' => 'page.linda.model', 'value' => 'claude-sonnet-5-5'],
            ['key' => 'page.dashboard.approval_wait_days', 'value' => 5],
            ['key' => 'page.branding.organization_name', 'value' => 'BINHS Cooperative'],
        ])->assertOk();

        $this->assertSame('claude-sonnet-5-5', LindaSetting::query()->value('model'));
        $this->assertSame(5, (int) DashboardSetting::current()->approval_wait_days);

        $linda = AuditLog::query()->where('auditable_type', (new LindaSetting)->getMorphClass())->latest('id')->first();
        $this->assertSame(AuditLogService::ACTOR_VENDOR, $linda->actor_type);

        $changed = AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->sole();
        $this->assertStringContainsString('Linda: Model set to Claude Sonnet 5.5', $changed->description);
        $this->assertSame('BINHS Cooperative', $this->crm('GET', $this->token)->json('site.name'));
    }

    public function test_the_changes_list_must_hold_one_to_200_changes_and_name_the_actor(): void
    {
        $version = $this->versionFor($this->token);

        $this->change($this->token, [], $version)->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'Send at least one change.']);

        $many = array_fill(0, 201, ['key' => 'menu.linda', 'value' => true]);
        $this->change($this->token, $many, $version)->assertUnprocessable()->assertJsonValidationErrors(['changes' => 'Send at most 200 changes at a time.']);

        $this->crm('PATCH', $this->token, ['version' => $version, 'changes' => [['key' => 'menu.linda', 'value' => false]]], ['Idempotency-Key' => 'k-1'])
            ->assertUnprocessable()->assertJsonValidationErrors(['actor']);

        $this->change($this->token, [['key' => 'menu.linda', 'value' => false], ['key' => 'menu.linda', 'value' => true]], $version)
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.1.key' => VendorSettingsChanges::DUPLICATE]);
    }

    public function test_a_missing_idempotency_key_is_refused(): void
    {
        $body = ['version' => $this->versionFor($this->token), 'changes' => [['key' => 'menu.linda', 'value' => false]], 'actor' => ['name' => 'Arvin Edubas']];

        $this->crm('PATCH', $this->token, $body)->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->crm('PATCH', $this->token, $body, ['Idempotency-Key' => str_repeat('k', 65)])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertSame([], app(MenuVisibility::class)->hidden());
    }

    public function test_the_same_key_and_body_replay_the_first_answer_and_another_body_is_refused(): void
    {
        $version = $this->versionFor($this->token);
        $first = $this->change($this->token, [['key' => 'menu.linda', 'value' => false]], $version, 'retry-1')->assertOk();

        $replay = $this->change($this->token, [['key' => 'menu.linda', 'value' => false]], $version, 'retry-1')
            ->assertOk()->assertHeader(VendorSettingsChanges::REPLAY_HEADER, 'true');
        $this->assertSame($first->json('version'), $replay->json('version'));
        $this->assertSame(1, AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->count(), 'a replay writes nothing');

        $this->change($this->token, [['key' => 'menu.gcash', 'value' => false]], $version, 'retry-1')
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key' => VendorSettingsChanges::KEY_REUSED]);
        $this->assertSame(['linda'], app(MenuVisibility::class)->hidden());
    }

    public function test_a_change_to_the_value_the_site_has_writes_nothing(): void
    {
        $this->change($this->token, [['key' => 'menu.linda', 'value' => true], ['key' => 'feature.fee_formulas', 'value' => true]])->assertOk();

        $this->assertSame(0, AuditLog::query()->where('action', VendorSettingsAudit::CHANGED)->count());
        $this->assertSame(0, AuditLog::query()->where('action', MenuVisibility::AUDIT_CHANGED)->count());
        $this->assertSame(0, ModuleSwitch::query()->count());
    }

    public function test_switching_a_backend_feature_off_and_on_again_within_its_ceiling(): void
    {
        config(['linda.open_questions' => true]);

        $this->change($this->token, [['key' => 'feature.linda_open_questions', 'value' => false]])->assertOk();
        $this->assertFalse(app(FeatureSwitches::class)->enabled('linda_open_questions'));

        $this->change($this->token, [['key' => 'feature.linda_open_questions', 'value' => true]])->assertOk();
        $this->assertTrue(app(FeatureSwitches::class)->enabled('linda_open_questions'));
    }
}
