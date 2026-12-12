<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AuditLog;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * The drafts API (plan §2.2, §5 "Shell"): a draft is never a loan, lists with
 * the registered ones, resumes where it was left, and can be discarded.
 */
class RegistrationDraftsTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_a_draft_is_saved_step_by_step_and_never_appears_as_a_loan(): void
    {
        $loans = Loan::query()->count();
        $id = $this->draft();

        $this->assertSame($loans, Loan::query()->count());

        $show = $this->getJson("/api/existing-loans/registrations/{$id}")->assertOk();
        $show->assertJsonPath('data.status', 'draft');
        $show->assertJsonPath('data.status_label', 'Draft');
        $show->assertJsonPath('data.member.id', $this->member->id);
        $show->assertJsonPath('data.steps.details.external_loan_no', 'OLD-0001');
        $show->assertJsonPath('data.steps.details.principal_amount', '12000.00');
        $show->assertJsonPath('data.completed_steps', ['member', 'details', 'fees', 'payments']);
        $show->assertJsonPath('data.confirmed', false);

        $this->step($id, 'nonsense', [])->assertNotFound();

        // Step saves are audited without personal data.
        $rows = AuditLog::query()->where('auditable_type', ExistingLoanRegistration::class)->where('auditable_id', $id)->pluck('description');
        $this->assertNotEmpty($rows);

        foreach ($rows as $description) {
            $this->assertStringNotContainsString((string) $this->member->last_name, (string) $description);
        }
    }

    public function test_the_list_shows_drafts_and_registered_loans_with_server_figures(): void
    {
        $draft = $this->draft(['external_loan_no' => 'OLD-0009']);
        $loan = $this->registered();

        $drafts = $this->getJson('/api/existing-loans/registrations?status=draft')->assertOk();
        $this->assertSame([$draft], array_column($drafts->json('data'), 'id'));

        $registered = $this->getJson('/api/existing-loans/registrations?status=registered')->assertOk();
        $row = $registered->json('data.0');
        $this->assertSame($loan->id, $row['loan']['id']);
        $this->assertSame('EXST-00001', $row['loan_number']);
        $this->assertSame('2026-01-15', $row['original_release_date']);
        $this->assertSame('12000.00', $row['original_loan_amount']);
        $this->assertSame('2720.00', $row['total_outstanding']);
        $this->assertSame('Current', $row['display_status_label']);
        $this->assertSame(1, $registered->json('meta.total'));

        $this->getJson('/api/existing-loans/registrations?search=old-0009')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_a_draft_can_be_discarded_and_a_registered_one_cannot(): void
    {
        $id = $this->draft();
        $this->deleteJson("/api/existing-loans/registrations/{$id}")->assertOk()
            ->assertJsonPath('message', 'Draft discarded.');
        $this->assertSame('discarded', ExistingLoanRegistration::query()->findOrFail($id)->status);
        $this->step($id, 'fees', ['items' => []])->assertUnprocessable()
            ->assertJsonPath('message', 'This draft was discarded, so it can\'t be changed.');

        $loan = $this->registered();
        $this->deleteJson("/api/existing-loans/registrations/{$loan->registration_id}")->assertUnprocessable()
            ->assertJsonPath('message', 'This loan is already registered. Corrections go through the loan\'s adjustments.');
    }
}
