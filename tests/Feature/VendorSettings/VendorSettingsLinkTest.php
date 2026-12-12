<?php

namespace Tests\Feature\VendorSettings;

use App\Http\Controllers\Api\VendorSettingsLinkController;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\VendorSettingsToken;
use App\Services\VendorSettings\VendorSettingsAudit;
use Database\Seeders\RoleAndPermissionSeeder;
use Spatie\Permission\Models\Permission;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Settings → Vendora Link → Settings Link (contract §6): the permission, the
 * administrator override for changes, the allow-list's rules, one active
 * token, and the audit rows.
 */
class VendorSettingsLinkTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    private const SECTION = '/api/settings/vendor-settings';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        config(['cache.default' => 'database', 'vendor_settings.enabled' => true]);
        $this->setUpOverrideHash();
    }

    private function openSuperAdmin(): string
    {
        $token = $this->tokenFor($this->superAdmin());
        $this->openOverride($token)->assertOk();

        return $token;
    }

    public function test_every_route_answers_404_while_the_code_switch_is_off(): void
    {
        config(['vendor_settings.enabled' => false]);
        $token = $this->openSuperAdmin();

        $this->asToken($token, 'GET', self::SECTION)->assertNotFound();
        $this->asToken($token, 'PUT', self::SECTION, ['enabled' => true])->assertNotFound();
        $this->asToken($token, 'POST', self::SECTION.'/token')->assertNotFound();
        $this->asToken($token, 'DELETE', self::SECTION.'/token')->assertNotFound();
    }

    public function test_the_permission_is_seeded_to_super_admin_only(): void
    {
        $this->assertTrue(Permission::query()->where('name', 'vendor_settings:manage')->exists());
        $this->assertContains('vendor_settings:manage', RoleAndPermissionSeeder::SUPER_ADMIN_ONLY_PERMISSIONS);

        foreach (Role::query()->where('name', '!=', 'super_admin')->get() as $role) {
            $this->assertFalse($role->hasPermissionTo('vendor_settings:manage'), $role->name.' must not hold vendor_settings:manage');
        }

        $this->asToken($this->tokenFor($this->staffWithRole('admin')), 'GET', self::SECTION)
            ->assertForbidden()->assertJsonPath('message', VendorSettingsLinkController::NO_ACCESS);
    }

    public function test_reads_need_no_override_and_changes_do(): void
    {
        $token = $this->tokenFor($this->superAdmin());
        $refusal = ['code' => 'override_required', 'message' => VendorSettingsLinkController::OVERRIDE_REQUIRED];

        $this->asToken($token, 'GET', self::SECTION)->assertOk()
            ->assertExactJson(['enabled' => false, 'allowed_ips' => [], 'token' => null, 'recent_changes' => []]);
        $this->asToken($token, 'PUT', self::SECTION, ['enabled' => true])->assertForbidden()->assertExactJson($refusal);
        $this->asToken($token, 'POST', self::SECTION.'/token')->assertForbidden()->assertExactJson($refusal);
        $this->asToken($token, 'DELETE', self::SECTION.'/token')->assertForbidden()->assertExactJson($refusal);
    }

    public function test_switch_and_allow_list_save_with_one_audit_row_and_a_no_change_save_writes_none(): void
    {
        $token = $this->openSuperAdmin();

        $this->asToken($token, 'PUT', self::SECTION, ['enabled' => true, 'allowed_ips' => ['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']])
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('allowed_ips', ['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']);

        $row = AuditLog::query()->where('action', VendorSettingsAudit::LINK_CHANGED)->sole();
        $this->assertSame('Vendora Settings Link changed: the settings link turned on; the allowed addresses set to 203.0.113.10, 198.51.100.0/24, 2001:db8::/32.', $row->description);
        $this->assertSame($this->superAdmin()->id, $row->user_id);

        $this->asToken($token, 'PUT', self::SECTION, ['enabled' => true])->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', VendorSettingsAudit::LINK_CHANGED)->count());
    }

    public function test_the_allow_list_is_refused_in_words(): void
    {
        $token = $this->openSuperAdmin();

        $this->asToken($token, 'PUT', self::SECTION, ['allowed_ips' => ['not-an-ip']])
            ->assertUnprocessable()->assertJsonValidationErrors(['allowed_ips.0' => 'Each allowed address is an IPv4 or IPv6 address, or a range such as 203.0.113.0/24.']);
        $this->asToken($token, 'PUT', self::SECTION, ['allowed_ips' => ['10.0.0.0/33']])
            ->assertUnprocessable()->assertJsonValidationErrors(['allowed_ips.0']);
        $this->asToken($token, 'PUT', self::SECTION, ['allowed_ips' => array_map(fn (int $i) => '10.0.0.'.$i, range(1, 21))])
            ->assertUnprocessable()->assertJsonValidationErrors(['allowed_ips' => 'List at most 20 allowed addresses.']);
        $this->asToken($token, 'PUT', self::SECTION, ['enabled' => 'maybe'])
            ->assertUnprocessable()->assertJsonValidationErrors(['enabled']);
    }

    public function test_issuing_shows_the_token_once_keeps_one_active_and_revoking_stops_it(): void
    {
        $token = $this->openSuperAdmin();

        $first = $this->asToken($token, 'POST', self::SECTION.'/token')->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $plain = (string) $first->json('token');
        $this->assertMatchesRegularExpression(VendorSettingsToken::TOKEN_PATTERN, $plain);
        $this->assertSame('vs_…'.substr($plain, -4), $first->json('hint'));
        $this->assertSame(hash('sha256', $plain), VendorSettingsToken::query()->active()->sole()->token_hash);

        $shown = $this->asToken($token, 'GET', self::SECTION)->assertOk();
        $this->assertSame($first->json('hint'), $shown->json('token.hint'));
        $this->assertSame($this->superAdmin()->full_name, $shown->json('token.created_by.name'));
        $this->assertStringNotContainsString($plain, (string) $shown->getContent());

        $second = $this->asToken($token, 'POST', self::SECTION.'/token')->assertCreated();
        $this->assertSame(1, VendorSettingsToken::query()->active()->count());
        $this->assertSame($second->json('hint'), VendorSettingsToken::query()->active()->sole()->hint);

        $this->asToken($token, 'PUT', self::SECTION, ['enabled' => true])->assertOk();
        $this->crm('GET', $plain)->assertUnauthorized();
        $this->crm('GET', (string) $second->json('token'))->assertOk();

        $this->asToken($token, 'DELETE', self::SECTION.'/token')->assertNoContent();
        $this->assertSame(0, VendorSettingsToken::query()->active()->count());
        $this->crm('GET', (string) $second->json('token'))->assertUnauthorized();

        $this->assertSame(
            [VendorSettingsAudit::TOKEN_ISSUED, VendorSettingsAudit::TOKEN_ISSUED, VendorSettingsAudit::TOKEN_REVOKED],
            AuditLog::query()->whereIn('action', [VendorSettingsAudit::TOKEN_ISSUED, VendorSettingsAudit::TOKEN_REVOKED])->orderBy('id')->pluck('action')->all(),
        );
        $this->assertSame(0, AuditLog::query()->where('description', 'like', '%'.$plain.'%')->count(), 'the token never reaches an audit row');
    }

    public function test_recent_changes_list_the_latest_changes_made_through_vendora_crm(): void
    {
        $crm = $this->linkOn();
        $this->change($crm, [['key' => 'menu.gcash', 'value' => false]])->assertOk();
        $this->change($crm, [['key' => 'menu.gcash', 'value' => true]])->assertOk();

        $recent = $this->asToken($this->tokenFor($this->superAdmin()), 'GET', self::SECTION)->assertOk()->json('recent_changes');

        $this->assertCount(2, $recent);
        $this->assertSame('Changed through Vendora CRM by Arvin Edubas: GCash menu shown', $recent[0]['description']);
        $this->assertSame('Changed through Vendora CRM by Arvin Edubas: GCash menu hidden', $recent[1]['description']);
        $this->assertMatchesRegularExpression('/\+08:00$/', $recent[0]['at']);
    }
}
