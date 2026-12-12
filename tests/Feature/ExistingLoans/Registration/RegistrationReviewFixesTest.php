<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AccountingJournal;
use App\Models\AccountingJournalLine;
use App\Models\AmortizationSchedule;
use App\Models\Borrower;
use App\Models\Document;
use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\OpeningBalancePoster;
use App\Services\Billing\BillableEvents;
use App\Services\ExistingLoans\Registration\RegistrationRegistrar;
use App\Services\RepaymentService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;
use Tests\Traits\PostsJournals;

/**
 * The money review's findings on PR #446: a void keeps an entered penalty, a
 * Loan No. taken after step 2, a reused Idempotency-Key, draft writes under
 * the draft's lock, and the opening-balances question for a loan released
 * after the opening balances' date.
 */
class RegistrationReviewFixesTest extends TestCase
{
    use BuildsRegistrations;
    use PostsJournals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_a_void_restores_an_entered_historical_penalty_instead_of_wiping_it(): void
    {
        // Periods 1 and 2 paid; period 3 (due Apr 15) charged ₱200.00 on the
        // record and never paid; periods 3 to 10 owed at the as-of date.
        $id = $this->draft(
            payments: $this->onTimePayments(2),
            penalties: [['period_number' => 3, 'charged_on' => '2026-04-20', 'amount' => '200.00']],
        );
        $this->reconcile($id, ['principal' => '10000.00', 'interest' => '3600.00', 'penalty' => '200.00', 'insurance' => '0.00'])->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $this->travelTo(Carbon::parse('2026-12-15 09:00', 'Asia/Manila'));
        $service = app(RepaymentService::class);
        $repayment = $service->processRepayment($loan->fresh(), 1560.0, '2026-12-15', $this->admin);
        $this->assertSame('200.00', (string) $repayment->penalty_applied);

        $service->voidRepayment($repayment->fresh(), 'Keyed on the wrong loan', $this->admin);

        $period = AmortizationSchedule::query()->where('loan_id', $loan->id)->where('period_number', 3)->sole();
        $this->assertSame('200.00', (string) $period->penalty_amount);
        $this->assertSame('0.00', (string) $period->penalty_paid);
    }

    public function test_a_loan_number_taken_after_step_2_answers_422_on_preview_reconcile_and_adjustment(): void
    {
        $id = $this->draft();
        $this->saveEntry(['external_loan_no' => 'OLD-0001'])->assertCreated();
        $message = 'Previous loan no. OLD-0001 is already on file as EXST-00001, for '.$this->member->full_name.' ('.$this->member->borrower_code.').';

        $this->preview($id)->assertUnprocessable()->assertJsonPath('errors.external_loan_no.0', $message);
        $this->reconcile($id, $this->matchingRecord())->assertUnprocessable()->assertJsonPath('errors.external_loan_no.0', $message);
        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
            'component' => 'principal',
            'recorded' => '2100.00',
            'reason' => 'Ledger card shows a charge never posted.',
            'document_id' => $this->memberDocument()->id,
        ])->assertUnprocessable()->assertJsonPath('errors.external_loan_no.0', $message);
    }

    public function test_an_idempotency_key_already_used_by_another_registration_is_refused_in_words(): void
    {
        $key = (string) Str::uuid();
        $first = $this->draft();
        $this->reconcile($first, $this->matchingRecord())->assertOk();
        $this->confirm($first, $key)->assertCreated();

        $second = $this->draft(['external_loan_no' => 'OLD-0002', 'confirm_duplicate' => true]);
        $this->reconcile($second, $this->matchingRecord())->assertOk();
        $loans = Loan::query()->count();

        $this->confirm($second, $key)->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', 'This Idempotency-Key was already used to register another loan. Save again with a new key.');

        $this->assertSame($loans, Loan::query()->count());
        $this->assertSame('draft', ExistingLoanRegistration::query()->findOrFail($second)->status);
    }

    public function test_the_same_key_with_a_different_opening_balances_answer_is_refused(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $key = (string) Str::uuid();

        $first = $this->confirm($id, $key, ['in_opening_balances' => false])->assertCreated();
        $this->confirm($id, $key, ['in_opening_balances' => false])->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->confirm($id, $key, ['in_opening_balances' => true])->assertUnprocessable()
            ->assertJsonPath('errors.idempotency_key.0', 'This Idempotency-Key was already used with a different answer about the opening balances. Save again with a new key.');
    }

    public function test_draft_writes_after_confirm_answer_409_and_a_registered_row_never_changes(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $adjustment = $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
            'component' => 'penalty',
            'recorded' => '0.00',
            'reason' => 'No penalty on the ledger card.',
            'document_id' => $this->memberDocument()->id,
        ])->assertCreated()->json('data.id');
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        // Read as a draft, then registered before the late writes run.
        $stale = ExistingLoanRegistration::query()->findOrFail($id);
        $this->confirm($id)->assertCreated();

        $registrar = app(RegistrationRegistrar::class);
        $late = [
            'discard' => fn () => $registrar->discard($stale, $this->admin),
            'step' => fn () => $registrar->saveStep($stale, 'fees', ['items' => []], $this->admin),
            'remove adjustment' => fn () => $registrar->removeAdjustment($stale, ExistingLoanAdjustment::query()->findOrFail($adjustment), $this->admin),
        ];

        foreach ($late as $write => $run) {
            try {
                $run();
                $this->fail("A late {$write} went through.");
            } catch (HttpResponseException $refused) {
                $this->assertSame(409, $refused->getResponse()->getStatusCode(), $write);
                $this->assertSame(RegistrationRegistrar::NO_LONGER_A_DRAFT, $refused->getResponse()->getData(true)['message'], $write);
            }
        }

        $registration = ExistingLoanRegistration::query()->findOrFail($id);
        $this->assertSame('registered', $registration->status);
        $this->assertSame(1, ExistingLoanAdjustment::query()->where('registration_id', $id)->count());

        $this->expectException(LogicException::class);
        $registration->update(['payload' => []]);
    }

    public function test_an_adjustment_of_a_registered_loan_never_changes(): void
    {
        $id = $this->draft();
        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
            'component' => 'penalty',
            'recorded' => '0.00',
            'reason' => 'No penalty on the ledger card.',
            'document_id' => $this->memberDocument()->id,
        ])->assertCreated();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->confirm($id)->assertCreated();

        $this->expectException(LogicException::class);
        ExistingLoanAdjustment::query()->where('registration_id', $id)->sole()->update(['reason' => 'Changed after registration.']);
    }

    public function test_a_loan_released_after_the_opening_balances_date_is_never_in_them_and_posts_without_asking(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances('2026-06-30');

        $id = $this->draft(['date_released' => '2026-07-15'], payments: []);
        $this->reconcile($id, ['principal' => '12000.00', 'interest' => '4320.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();

        $this->getJson("/api/existing-loans/registrations/{$id}")->assertOk()
            ->assertJsonPath('data.opening_balances.answer_required', false);
        $this->preview($id)->assertOk()->assertJsonPath('data.opening_balances.answer_required', false);

        $this->confirm($id, body: ['in_opening_balances' => true])->assertUnprocessable()
            ->assertJsonPath('errors.in_opening_balances.0', 'This loan was released on Jul 15, 2026, after the opening balances\' date (Jun 30, 2026), so its balance can\'t be in them.');

        $loanId = $this->confirm($id)->assertCreated()->json('data.id');

        $journal = AccountingJournal::query()->where('source', 'existing_loan')->sole();
        $this->assertSame($loanId, $journal->postable_id);
        $receivable = AccountMap::resolve()->accountFor('loans_receivable');
        $this->assertSame(1200000, (int) AccountingJournalLine::query()
            ->where('accounting_journal_id', $journal->id)
            ->where('accounting_account_id', $receivable)
            ->value('debit'));
    }

    public function test_a_past_penalty_is_entered_only_on_a_period_due_before_the_as_of_date(): void
    {
        $id = $this->draft();

        $this->step($id, 'payments', [
            'payments' => $this->onTimePayments(10),
            'penalties' => [['period_number' => 11, 'charged_on' => '2026-12-09', 'amount' => '20.00']],
        ])->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors): bool => $errors['penalties.0.period_number'][0]
                === 'Period 11 falls due on Dec 15, 2026, after the balances-as-of date (Dec 9, 2026). Lendy charges its penalties from then on.');
    }

    public function test_lowering_the_principal_below_the_deducted_fees_is_refused_before_anything_is_worked_out(): void
    {
        $id = $this->draft(fees: [['name' => 'Processing fee', 'type' => 'processing_fee', 'amount' => '11000.00', 'status' => 'deducted']]);
        $this->step($id, 'details', $this->details(['principal_amount' => '10000.00']))->assertOk();

        $this->preview($id)->assertUnprocessable()
            ->assertJsonPath('errors.items.0', 'The fees deducted from proceeds (₱11,000.00) are more than the original loan amount (₱10,000.00).');
    }

    public function test_an_unreadable_registration_fee_falls_back_to_the_list_price_and_zero_stays_allowed(): void
    {
        Log::spy();

        config(['existing_loans.registration_fee' => 'twenty pesos']);
        $this->assertSame(2000, BillableEvents::registrationFeeCentavos());
        Log::shouldHaveReceived('warning')->once();

        config(['existing_loans.registration_fee' => '0']);
        $this->assertSame(0, BillableEvents::registrationFeeCentavos());

        config(['existing_loans.registration_fee' => '0.00']);
        $this->assertSame(0, BillableEvents::registrationFeeCentavos());
    }

    private function memberDocument(): Document
    {
        return Document::query()->create([
            'documentable_type' => Borrower::class,
            'documentable_id' => $this->member->id,
            'type' => 'other',
            'label' => 'Ledger card',
            'file_path' => 'documents/ledger-card.pdf',
            'original_filename' => 'ledger-card.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by' => $this->admin->id,
        ]);
    }

    private function finaliseOpeningBalances(string $asOf): void
    {
        app(OpeningBalancePoster::class)->post(
            [
                ['account_id' => $this->account('1010'), 'debit' => 100000, 'credit' => 0],
                ['account_id' => $this->account(OpeningBalancePoster::OPENING_EQUITY_CODE), 'debit' => 0, 'credit' => 100000],
            ],
            $asOf,
            ['reference' => OpeningBalancePoster::REFERENCE],
            null,
            $this->admin->id,
        );
    }
}
