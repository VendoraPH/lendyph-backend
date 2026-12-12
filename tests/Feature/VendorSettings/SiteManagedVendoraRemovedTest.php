<?php

namespace Tests\Feature\VendorSettings;

use App\Models\AuditLog;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Vendora Settings Link, contract §8: every Vendora control lives in Vendora
 * CRM. The site's Menu Visibility page and override, its Vendora Link pages
 * and their permissions are gone; the hidden list stays for every screen.
 */
class SiteManagedVendoraRemovedTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH;

    private const PERMISSIONS = ['menu_visibility:manage', 'vendor_usage:manage', 'vendor_settings:manage'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        config(['vendor_usage.enabled' => true, 'vendor_settings.enabled' => true]);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_12_200400_remove_site_managed_vendora_permissions.php');
    }

    public function test_the_site_pages_routes_answer_404_and_the_hidden_list_stays(): void
    {
        $token = $this->tokenFor($this->superAdmin());

        foreach ([
            ['GET', '/api/menu-visibility'], ['PUT', '/api/menu-visibility'],
            ['POST', '/api/menu-visibility/override'], ['DELETE', '/api/menu-visibility/override'],
            ['GET', '/api/settings/vendor-usage'], ['PATCH', '/api/settings/vendor-usage'], ['POST', '/api/settings/vendor-usage/token'],
            ['GET', '/api/settings/vendor-settings'], ['PUT', '/api/settings/vendor-settings'], ['POST', '/api/settings/vendor-settings/token'],
        ] as [$method, $uri]) {
            $this->asToken($token, $method, $uri)->assertNotFound();
        }

        $this->hideModules(['gcash']);
        $this->asToken($this->tokenFor($this->staffWithRole('loan_officer')), 'GET', '/api/menu-visibility/hidden')
            ->assertOk()->assertJsonPath('data.hidden', ['gcash']);
        $this->assertFalse(Schema::hasTable('menu_visibility_overrides'));
    }

    public function test_a_fresh_database_has_none_of_the_permissions(): void
    {
        $this->assertSame([], Permission::query()->whereIn('name', self::PERMISSIONS)->pluck('name')->all());
    }

    public function test_the_migration_removes_them_and_their_grants_with_one_system_row(): void
    {
        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }
        Role::findByName('super_admin', 'web')->givePermissionTo(self::PERMISSIONS);
        Role::findByName('admin', 'web')->givePermissionTo('menu_visibility:manage');
        $this->staffWithRole('loan_officer')->givePermissionTo('vendor_usage:manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->migration()->up();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame(0, Permission::query()->whereIn('name', self::PERMISSIONS)->count());
        $this->assertSame(0, DB::table('model_has_permissions')->whereNotIn('permission_id', Permission::query()->pluck('id'))->count());

        $row = AuditLog::query()->where('action', 'permissions_removed')->sole();
        $this->assertNull($row->user_id);
        $this->assertSame(1, $row->old_values['user_grants']);
        $this->assertSame(['admin', 'super_admin'], collect(array_keys($row->old_values['roles']))->map(fn (string $name) => preg_replace('/^".*" \((.*)\)$/', '$1', $name))->sort()->values()->all());
        $this->assertStringStartsWith('Permissions removed by migration 2026_12_12_200400_remove_site_managed_vendora_permissions: ', $row->description);

        $this->migration()->up();
        $this->assertSame(1, AuditLog::query()->where('action', 'permissions_removed')->count(), 'a re-run writes nothing');
    }
}
