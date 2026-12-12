<?php

use App\Services\AuditLogService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Vendora Settings Link, contract §8 (Arvin, 2026-12-12): every Vendora
 * control lives in Vendora CRM, so the site loses the pages these permissions
 * opened (Settings → Menu Visibility and Settings → Vendora Link) and the
 * permissions themselves: `menu_visibility:manage`, `vendor_usage:manage` and
 * `vendor_settings:manage`, with every role and user grant of them.
 *
 * One audit row records it as a system change, naming each role that held one
 * and what it lost; a database where nobody held them (a fresh one) gets no
 * row. The deletes and the row are one transaction. Idempotent: a re-run
 * finds nothing and writes nothing.
 * RoleAndPermissionSeeder no longer lists them, so a fresh database never has
 * them.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['menu_visibility:manage', 'vendor_usage:manage', 'vendor_settings:manage'];

    private const NAME = '2026_12_12_200400_remove_site_managed_vendora_permissions';

    public function up(): void
    {
        $permissions = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('name', 'id');

        if ($permissions->isEmpty()) {
            return;
        }

        $held = DB::table('role_has_permissions')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->whereIn('role_has_permissions.permission_id', $permissions->keys())
            ->orderBy('roles.id')
            ->get(['roles.name as role', 'roles.display_name as display_name', 'role_has_permissions.permission_id as permission_id']);

        $byRole = [];

        foreach ($held as $row) {
            $name = is_string($row->display_name) && trim($row->display_name) !== '' ? sprintf('"%s" (%s)', $row->display_name, $row->role) : (string) $row->role;
            $byRole[$name][] = (string) $permissions[$row->permission_id];
        }

        DB::transaction(function () use ($permissions, $byRole): void {
            $userGrants = DB::table('model_has_permissions')->whereIn('permission_id', $permissions->keys())->count();

            DB::table('role_has_permissions')->whereIn('permission_id', $permissions->keys())->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $permissions->keys())->delete();
            DB::table('permissions')->whereIn('id', $permissions->keys())->delete();

            if ($byRole === [] && $userGrants === 0) {
                return;
            }

            AuditLogService::log(
                'permissions_removed',
                null,
                ['permissions' => $permissions->values()->sort()->values()->all(), 'roles' => $byRole, 'user_grants' => $userGrants],
                ['permissions' => [], 'roles' => []],
                sprintf(
                    'Permissions removed by migration %s: Menu Visibility and the Vendora Billing and Settings Links are now managed only in Vendora CRM (%s).',
                    self::NAME,
                    $byRole === [] ? 'held by users only' : 'removed from '.implode(', ', array_keys($byRole)),
                ),
                asSystem: true,
            );
        });

        DB::afterCommit(fn () => $this->forgetCachedPermissions());
    }

    /** The pages these opened are gone, so nothing is put back. */
    public function down(): void {}

    private function forgetCachedPermissions(): void
    {
        if (app()->bound(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
