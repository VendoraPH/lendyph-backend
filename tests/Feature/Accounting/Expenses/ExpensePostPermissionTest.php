<?php

namespace Tests\Feature\Accounting\Expenses;

use App\Models\AuditLog;
use App\Models\Role;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * `expenses:post`: super_admin, admin and accountant, from the seeder on a
 * fresh database and from the migration on one already migrated.
 */
class ExpensePostPermissionTest extends TestCase
{
    use SetupLendyPH;

    private const MIGRATION = '2026_12_28_100200_add_expense_post_permission';

    private const HOLDERS = ['accountant', 'admin', 'super_admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_a_fresh_seed_grants_it_to_the_three_roles_only(): void
    {
        $this->assertSame(self::HOLDERS, $this->holders());

        $this->migration()->down();
        $this->assertFalse(Permission::query()->where('name', 'expenses:post')->exists());

        $this->seed(RoleAndPermissionSeeder::class);
        $this->assertSame(self::HOLDERS, $this->holders());
    }

    public function test_the_migration_grants_the_same_roles_with_one_system_audit_row_each(): void
    {
        $this->migration()->down();
        Auth::logout();
        $before = AuditLog::query()->max('id') ?? 0;

        $this->migration()->up();

        $this->assertSame(self::HOLDERS, $this->holders());

        $rows = AuditLog::query()->where('id', '>', $before)->get();
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame(['role_permissions_changed', null], [$row->action, $row->user_id]);
            $this->assertSame(['expenses:post'], array_values(array_diff($row->new_values['permissions'], $row->old_values['permissions'])));
            $this->assertSame([], array_diff($row->old_values['permissions'], $row->new_values['permissions']));
            $this->assertStringContainsString(self::MIGRATION, (string) $row->description);
        }
    }

    public function test_a_second_run_changes_nothing_and_keeps_a_grant_an_admin_made(): void
    {
        Role::findByName('general_bookkeeper')->givePermissionTo('expenses:post');
        $counts = $this->counts();

        $this->migration()->up();

        $this->assertSame($counts, $this->counts());
        $this->assertContains('general_bookkeeper', $this->holders());
    }

    public function test_an_accountant_role_built_by_hand_and_a_missing_role_are_left_alone(): void
    {
        $this->migration()->down();
        Role::findByName('accountant')->update(['is_system' => false]);
        Role::findByName('admin')->delete();

        $this->migration()->up();

        $this->assertSame(['super_admin'], $this->holders());
        $this->assertFalse(Role::query()->where('name', 'admin')->exists());
    }

    /** @return list<string> */
    private function holders(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return Role::query()->whereHas('permissions', fn ($permissions) => $permissions->where('name', 'expenses:post'))
            ->orderBy('name')->pluck('name')->all();
    }

    /** @return list<int> */
    private function counts(): array
    {
        return [DB::table('permissions')->count(), DB::table('role_has_permissions')->count(), AuditLog::query()->count()];
    }

    private function migration(): object
    {
        return require database_path('migrations/'.self::MIGRATION.'.php');
    }
}
