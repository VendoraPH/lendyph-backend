<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\Borrower;
use App\Models\Loan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Fields the Wave 3b screens read: a draft's co-makers by name, and how a
 * loan entered Lendy on the Payment Entry list's summary rows and on its
 * Statement of Account.
 */
class RegisteredLoanScreenFieldsTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_a_draft_lists_its_co_makers_by_id_name_and_member_code_only_in_their_order(): void
    {
        $first = Borrower::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);
        $second = Borrower::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->getJson("/api/existing-loans/registrations/{$id}")->assertOk()->assertJsonPath('data.co_makers', []);

        $this->step($id, 'details', $this->details(['co_maker_ids' => [$second->id, $first->id]]))->assertOk();

        $draft = $this->getJson("/api/existing-loans/registrations/{$id}")->assertOk()->json('data');

        $this->assertSame([$second->id, $first->id], $draft['steps']['details']['co_maker_ids']);
        $this->assertSame([
            ['id' => $second->id, 'name' => $second->full_name, 'member_code' => $second->borrower_code],
            ['id' => $first->id, 'name' => $first->full_name, 'member_code' => $first->borrower_code],
        ], $draft['co_makers']);
    }

    public function test_payment_entry_summary_rows_say_how_each_loan_entered_lendy(): void
    {
        $registered = $this->registered();
        $native = $this->createReleasedLoan();

        $rows = collect($this->getJson('/api/loans?view=summary&status=collectible&per_page=100')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('existing_loan', $rows[$registered->id]['registration_source']);
        $this->assertSame('Registered existing loan', $rows[$registered->id]['registration_source_label']);
        $this->assertSame('2026-12-09', $rows[$registered->id]['payments_counted_until']);

        $this->assertSame('application', $rows[$native->id]['registration_source']);
        $this->assertSame('Loan application', $rows[$native->id]['registration_source_label']);
        $this->assertNull($rows[$native->id]['payments_counted_until']);
    }

    public function test_the_statement_of_account_says_how_the_loan_entered_lendy_even_with_no_past_payment(): void
    {
        $id = $this->draft(payments: []);
        $this->reconcile($id, ['principal' => '12000.00', 'interest' => '4320.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();
        $registered = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
        $native = $this->createReleasedLoan();

        $this->getJson("/api/reports/statement-of-account/{$registered->id}")->assertOk()
            ->assertJsonPath('data.loan.registration_source', 'existing_loan')
            ->assertJsonPath('data.loan.registration_source_label', 'Registered existing loan');

        $this->getJson("/api/reports/statement-of-account/{$native->id}")->assertOk()
            ->assertJsonPath('data.loan.registration_source', 'application')
            ->assertJsonPath('data.loan.registration_source_label', 'Loan application');
    }

    public function test_registered_summary_rows_cost_no_query_per_row(): void
    {
        $this->registered();
        $this->createReleasedLoan();
        $small = $this->queriesForAPage();

        foreach (['OLD-0002', 'OLD-0003', 'OLD-0004'] as $number) {
            $this->registered(['external_loan_no' => $number, 'confirm_duplicate' => true]);
        }

        $this->assertSame(4, Loan::query()->where('registration_source', 'existing_loan')->count());
        $this->assertSame($small, $this->queriesForAPage(), 'view=summary is doing per-row work for registered loans');
    }

    private function queriesForAPage(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/loans?view=summary&status=collectible&per_page=100')->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
