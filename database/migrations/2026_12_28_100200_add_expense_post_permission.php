<?php

use App\Models\Role;
use App\Services\RolePermissionAudit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * `expenses:post`: put a drafted expense in the books. Defined ahead of the
 * drafts that need it, so no route checks it yet and nobody's access changes.
 *
 * Mirrors 2026_11_16_100000_add_linda_permissions: granted here on
 * already-migrated deployments, and by RoleAndPermissionSeeder on a fresh
 * database. super_admin, admin and accountant only; a bookkeeper prepares an
 * expense and someone else posts it, as with `journals:post`. An `accountant`
 * role built by hand (not a system role) is left as its site made it, as
 * 2026_11_09_120000 left it.
 *
 * Each role whose list changes gets one `role_permissions_changed` audit row
 * with no user. Safe to run again; nothing is revoked.
 */
return new class extends Migration
{
    private const PERMISSION = 'expenses:post';

    private const ROLES = ['super_admin', 'admin', 'accountant'];

    private const NAME = '2026_12_28_100200_add_expense_post_permission';

    public function up(): void
    {
        $guard = 'web';

        DB::table('permissions')->insertOrIgnore([
            'name' => self::PERMISSION,
            'guard_name' => $guard,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('permissions')->where('guard_name', $guard)->where('name', self::PERMISSION)->value('id');

        $roles = Role::query()->where('guard_name', $guard)->whereIn('name', self::ROLES)->get()
            ->filter(fn (Role $role) => in_array($role->name, self::ROLES, true))
            ->reject(fn (Role $role) => $role->name === 'accountant' && ! $role->is_system);

        foreach ($roles as $role) {
            $before = RolePermissionAudit::names($role);

            DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);

            RolePermissionAudit::record(
                $role,
                $before,
                RolePermissionAudit::names($role),
                sprintf('Permissions for role %s changed by migration %s: added %s', $role->auditName(), self::NAME, self::PERMISSION),
            );
        }

        DB::afterCommit(fn () => $this->forgetCachedPermissions());
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')->where('guard_name', 'web')->where('name', self::PERMISSION)->pluck('id');

        if ($permissionIds->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
            DB::table('permissions')->whereIn('id', $permissionIds)->delete();
        }

        DB::afterCommit(fn () => $this->forgetCachedPermissions());
    }

    private function forgetCachedPermissions(): void
    {
        if (app()->bound(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
