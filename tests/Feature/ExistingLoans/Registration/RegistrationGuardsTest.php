<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\Role;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Plan §7.1, guards 24–25 (§2.7, §2.8, D1, D12): the permissions and their
 * migration, the switch, access in words, and the `registration_source`
 * backfill.
 */
class RegistrationGuardsTest extends TestCase
{
    use BuildsRegistrations;

    private const PERMISSIONS = ['existing_loans:view', 'existing_loans:create', 'existing_loans:reconcile', 'usage:view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_permissions_are_seeded_for_admin_and_super_admin_only_and_mirrored_in_a_migration(): void
    {
        foreach (Role::query()->with('permissions')->get() as $role) {
            $held = array_intersect(self::PERMISSIONS, $role->permissions->pluck('name')->all());
            $expected = in_array($role->name, ['admin', 'super_admin'], true) ? self::PERMISSIONS : [];
            $this->assertEqualsCanonicalizing($expected, array_values($held), "role {$role->name}");
        }

        $migration = file_get_contents(database_path('migrations/2026_12_09_100500_add_existing_loans_permissions.php'));

        foreach (self::PERMISSIONS as $permission) {
            $this->assertStringContainsString("'{$permission}'", (string) $migration);
        }
    }

    public function test_every_route_answers_404_while_the_switch_is_off(): void
    {
        $id = $this->startDraft();
        config(['existing_loans.enabled' => false]);

        $this->getJson('/api/existing-loans/registrations')->assertNotFound();
        $this->postJson('/api/existing-loans/registrations')->assertNotFound();
        $this->getJson("/api/existing-loans/registrations/{$id}")->assertNotFound();
        $this->postJson("/api/existing-loans/registrations/{$id}/preview")->assertNotFound();
        $this->postJson("/api/existing-loans/registrations/{$id}/confirm")->assertNotFound();

        // The quick entry is untouched by this switch.
        $this->saveEntry()->assertCreated();
    }

    public function test_access_is_refused_in_words(): void
    {
        $viewer = $this->staffWith(['existing_loans:view'], [$this->branch->id]);
        $this->actingAs($viewer);

        $this->getJson('/api/existing-loans/registrations')->assertOk();
        $this->postJson('/api/existing-loans/registrations')->assertForbidden()
            ->assertJsonPath('message', 'Registering an existing loan needs the permission to create existing loans.');

        $nobody = $this->staffWith(['loans:view'], [$this->branch->id]);
        $this->actingAs($nobody);
        $this->getJson('/api/existing-loans/registrations')->assertForbidden()
            ->assertJsonPath('message', 'Viewing existing loan registrations needs the permission to view existing loans.');

        // Confirming also needs loans:create and borrowers:view.
        $this->actingAs($this->admin);
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $clerk = $this->staffWith(['existing_loans:view', 'existing_loans:create', 'borrowers:view'], [$this->branch->id]);
        $this->actingAs($clerk);
        $this->confirm($id)->assertForbidden()
            ->assertJsonPath('message', 'Registering an existing loan also needs the permissions to create loans and to view members.');
    }

    public function test_the_csv_import_backfill_marks_only_imported_loans_and_dry_run_writes_nothing(): void
    {
        $native = $this->createReleasedLoan();
        $imported = Loan::query()->findOrFail($this->saveEntry(['external_loan_no' => 'IMP-1'])->assertCreated()->json('data.id'));
        $registered = $this->registered(['external_loan_no' => 'REG-1']);

        // As a deployment reads before the backfill.
        DB::table('loans')->whereIn('id', [$native->id, $imported->id])->update(['registration_source' => 'application']);
        $audits = AuditLog::query()->count();

        Artisan::call('loans:backfill-registration-source', ['--dry-run' => true]);
        $this->assertStringContainsString('1 loan', Artisan::output());
        $this->assertSame('application', $imported->fresh()->registration_source);
        $this->assertSame($audits, AuditLog::query()->count());

        Artisan::call('loans:backfill-registration-source');
        $this->assertSame('csv_import', $imported->fresh()->registration_source);
        $this->assertSame('application', $native->fresh()->registration_source);
        $this->assertSame('existing_loan', $registered->fresh()->registration_source);
        $this->assertSame($audits + 1, AuditLog::query()->count());
        $this->assertSame('loan_registration_source_backfilled', AuditLog::query()->latest('id')->first()->action);

        // Idempotent: a second run changes nothing and writes no row.
        Artisan::call('loans:backfill-registration-source');
        $this->assertSame($audits + 1, AuditLog::query()->count());
    }
}
