<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AmortizationSchedule;
use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\Borrower;
use App\Models\Branch;
use App\Models\ExistingLoanRegistration;
use App\Models\HistoricalPayment;
use App\Models\Loan;
use App\Models\LoanApprovalStep;
use App\Models\Repayment;
use App\Services\RepaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Plan §7.1, activation tests 9–14 and 18 (§5 "Activation", §3.4, §3.7).
 */
class RegistrationActivationTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_it_registers_in_one_transaction_as_an_ongoing_loan_with_its_history(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $response = $this->confirm($id)->assertCreated();
        $loan = Loan::query()->findOrFail($response->json('data.id'));

        $response->assertJsonPath('message', 'Existing loan EXST-00001 registered.');
        $response->assertJsonPath('data.display_number', 'EXST-00001');
        $response->assertJsonPath('data.registration_id', $id);

        $this->assertSame('ongoing', $loan->status);
        $this->assertSame('existing_loan', $loan->registration_source);
        $this->assertSame('OLD-0001', $loan->external_loan_no);
        $this->assertSame('EXST-00001', $loan->loan_account_number);
        $this->assertSame('2026-01-15', $loan->released_at->toDateString());
        $this->assertNull($loan->released_by);
        $this->assertSame('2026-12-09 10:00:00', $loan->registered_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->admin->id, $loan->registered_by);
        $this->assertSame('2026-12-09', $loan->imported_arrears_baseline->toDateString());
        $this->assertSame($id, $loan->registration_id);
        $this->assertSame(Loan::SCHEDULE_ROUNDING_EXACT, $loan->schedule_rounding);
        $this->assertSame($this->branch->id, $loan->branch_id);

        $this->assertSame(0, LoanApprovalStep::query()->where('loan_id', $loan->id)->count());
        // Historical money is never a receipt: cash and collection figures
        // can't count it (D2).
        $this->assertSame(0, Repayment::query()->where('loan_id', $loan->id)->count());
        $this->assertSame(10, HistoricalPayment::query()->where('loan_id', $loan->id)->count());

        $periods = AmortizationSchedule::query()->where('loan_id', $loan->id)->orderBy('period_number')->get();
        $this->assertCount(12, $periods);
        $this->assertSame(array_fill(0, 10, 'paid'), $periods->take(10)->pluck('status')->all());
        $this->assertSame('pending', $periods[10]->status);

        $registration = ExistingLoanRegistration::query()->findOrFail($id);
        $this->assertSame('registered', $registration->status);
        $this->assertSame($loan->id, $registration->loan_id);
        $this->assertNotNull($registration->registered_at);
    }

    public function test_the_registered_loans_summary_equals_the_confirmed_figures_else_409_and_nothing_is_written(): void
    {
        $loan = $this->registered();

        $summary = $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data');
        $this->assertEquals(2000.0, $summary['outstanding_principal']);
        $this->assertEquals(720.0, $summary['outstanding_interest']);
        $this->assertEquals(2720.0, $summary['total_outstanding']);
        $this->assertSame('2026-12-15', $summary['next_due_date']);

        $confirmed = ExistingLoanRegistration::query()->findOrFail($loan->registration_id)->confirmed_figures;
        $this->assertSame('2000.00', $confirmed['outstanding_principal']);
        $this->assertSame('2720.00', $confirmed['total_outstanding']);

        // A product rule that changes the replay after the balances were
        // confirmed: the figures no longer agree, so nothing is written.
        $id = $this->draft(['external_loan_no' => 'OLD-0002', 'confirm_duplicate' => true]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->product->update(['interest_method' => 'diminishing']);

        $loans = Loan::query()->count();
        $events = BillableEvent::query()->count();

        $this->confirm($id)->assertConflict()
            ->assertJsonPath('message', 'The balances changed since they were compared with your record (a loan product setting may have changed). Open the Reconciliation step, compare them again, then save.');

        $this->assertSame($loans, Loan::query()->count());
        $this->assertSame($events, BillableEvent::query()->count());
        $this->assertSame(0, HistoricalPayment::query()->where('registration_id', $id)->count());
        $this->assertSame('draft', ExistingLoanRegistration::query()->findOrFail($id)->status);
    }

    public function test_a_duplicate_original_loan_number_is_refused_ignoring_case_and_spaces_also_against_lendy_numbers(): void
    {
        $this->registered();

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->step($id, 'details', $this->details(['external_loan_no' => '  old-0001 ']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.external_loan_no.0', 'Previous loan no. old-0001 is already on file as EXST-00001, for '.$this->member->full_name.' ('.$this->member->borrower_code.').');

        $native = $this->createReleasedLoan();
        $this->step($id, 'details', $this->details(['external_loan_no' => strtolower((string) $native->loan_account_number)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('external_loan_no');
    }

    public function test_the_same_idempotency_key_replays_the_first_answer_and_another_confirm_answers_409(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $key = (string) Str::uuid();

        $first = $this->confirm($id, $key)->assertCreated();
        $again = $this->confirm($id, $key)->assertCreated();

        $this->assertSame($first->json(), $again->json());
        $this->assertSame(1, Loan::query()->where('external_loan_no', 'OLD-0001')->count());
        $this->assertSame(1, BillableEvent::query()->where('event_type', 'existing_loan_registration')->count());

        $this->confirm($id, (string) Str::uuid())->assertConflict()
            ->assertJsonPath('message', 'This draft was already registered as loan EXST-00001.');

        $this->postJson("/api/existing-loans/registrations/{$id}/confirm")
            ->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', 'This save needs an Idempotency-Key header (a UUID), so a second click never registers the loan twice.');
    }

    public function test_a_failed_registration_writes_no_loan_and_no_billable_event(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        // The product's range moves after the draft was checked: the rate is
        // now outside it, and the save is refused as a whole.
        $this->product->update(['interest_rate' => 2.5, 'min_interest_rate' => 1]);
        $loans = Loan::query()->count();

        $this->confirm($id)->assertUnprocessable()->assertJsonValidationErrors('interest_rate');

        $this->assertSame($loans, Loan::query()->count());
        $this->assertSame(0, BillableEvent::query()->count());
        $this->assertSame(0, HistoricalPayment::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'existing_loan_registered')->count());
    }

    public function test_a_fully_paid_loan_a_withdrawn_member_or_another_branchs_member_is_refused(): void
    {
        // Ten periods on time, then the last two paid off on the as-of date.
        $id = $this->draft(payments: [
            ...$this->onTimePayments(10),
            ['payment_date' => '2026-12-09', 'amount' => '2720.00', 'method' => 'cash'],
        ]);
        $this->reconcile($id, ['principal' => '0.00', 'interest' => '0.00', 'penalty' => '0.00', 'insurance' => '0.00'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.payments.0', 'The payments entered pay this loan in full. Only active loans can be registered.');

        $withdrawn = Borrower::factory()->create(['branch_id' => $this->branch->id, 'status' => 'withdrawn']);
        $other = $this->startDraft();
        $this->step($other, 'member', ['borrower_id' => $withdrawn->id])->assertUnprocessable()->assertJsonValidationErrors('borrower_id');

        $elsewhere = Branch::factory()->create();
        $outsider = Borrower::factory()->create(['branch_id' => $elsewhere->id, 'status' => 'active']);
        $clerk = $this->staffWith(['existing_loans:view', 'existing_loans:create', 'loans:create', 'borrowers:view'], [$this->branch->id]);
        $this->actingAs($clerk);
        $mine = $this->startDraft();
        $this->step($mine, 'member', ['borrower_id' => $outsider->id])->assertNotFound();

        // Another branch's registration answers 404 too.
        $this->actingAs($this->admin);
        $theirs = $this->startDraft();
        $this->step($theirs, 'member', ['borrower_id' => $outsider->id])->assertOk();
        $this->actingAs($clerk);
        $this->getJson("/api/existing-loans/registrations/{$theirs}")->assertNotFound();
        $this->preview($theirs)->assertNotFound();
    }

    public function test_a_lendy_payment_after_registration_continues_from_the_reconciled_balance(): void
    {
        $loan = $this->registered();
        $payments = app(RepaymentService::class);

        try {
            $payments->processRepayment($loan, 1360.0, '2026-12-09', $this->admin);
            $this->fail('A payment dated on the as-of date was accepted.');
        } catch (ValidationException $refused) {
            $this->assertArrayHasKey('payment_date', $refused->errors());
        }

        $this->travelTo(Carbon::parse('2026-12-15 09:00', 'Asia/Manila'));
        $repayment = $payments->processRepayment($loan->fresh(), 1360.0, '2026-12-15', $this->admin);

        $this->assertSame('1000.00', (string) $repayment->principal_applied);
        $this->assertSame('360.00', (string) $repayment->interest_applied);
        $this->assertSame('paid', AmortizationSchedule::query()->where('loan_id', $loan->id)->where('period_number', 11)->value('status'));
    }

    public function test_the_audit_trail_records_the_registration_with_original_and_entry_dates_in_words(): void
    {
        $loan = $this->registered();

        $row = AuditLog::query()->where('action', 'existing_loan_registered')->sole();

        $this->assertSame(Loan::class, $row->auditable_type);
        $this->assertSame($loan->id, $row->auditable_id);
        $this->assertSame(
            'Existing loan EXST-00001 (previous loan no. OLD-0001) registered for '.$this->member->full_name.' ('.$this->member->borrower_code.') by '.$this->admin->full_name.', entered Dec 9, 2026 at 10:00 AM; originally released Jan 15, 2026; Loan Amount ₱12,000.00, deductions ₱0.00, net proceeds ₱12,000.00; balances as of Dec 9, 2026: Principal Balance ₱2,000.00, unpaid interest ₱720.00, unpaid penalty ₱0.00, insurance premium owed ₱0.00, Total Outstanding ₱2,720.00; 10 past payments, 0 past penalties, 0 fees, 0 adjustments.',
            $row->description,
        );
    }
}
