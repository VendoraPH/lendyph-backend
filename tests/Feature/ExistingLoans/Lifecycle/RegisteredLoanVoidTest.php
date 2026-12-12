<?php

namespace Tests\Feature\ExistingLoans\Lifecycle;

use App\Models\AccountingJournal;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\Borrower;
use App\Models\Collateral;
use App\Models\Document;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Models\LoanAdjustment;
use App\Models\Repayment;
use App\Services\Accounting\OpeningBalancePoster;
use App\Services\RepaymentService;
use Illuminate\Support\Carbon;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;
use Tests\Traits\PostsJournals;

/**
 * Voiding a registered existing loan (plan §3.7): only while it has no
 * activity in Lendy, by a `loans:void` holder. It reverses the opening
 * position, appends the registration charge's reversal, marks the
 * registration voided and writes one audit row in words. With activity it is
 * refused in words, pointing at a balance adjustment. The opening position
 * can't be reversed by hand on the Journals screen.
 */
class RegisteredLoanVoidTest extends TestCase
{
    use BuildsRegistrations;
    use PostsJournals;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_a_loan_with_no_activity_is_voided_with_its_journal_and_charge_reversed(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances('2026-06-30');
        $loan = $this->registeredOutsideOpeningBalances();
        $opening = AccountingJournal::query()->where('source', 'existing_loan')->sole();
        $charge = BillableEvent::query()->where('loan_id', $loan->id)->sole();

        $this->patchJson("/api/loans/{$loan->id}/void")
            ->assertOk()
            ->assertJsonPath('message', 'Loan voided.')
            ->assertJsonPath('data.status', 'void');

        $this->assertSame('void', $loan->fresh()->status);
        $this->assertSame('reversed', $opening->fresh()->status);
        $reversal = AccountingJournal::query()->where('reverses_journal_id', $opening->id)->sole();
        $this->assertSame('posted', $reversal->status);
        $this->assertSame('2026-12-09', Carbon::parse($reversal->date)->toDateString());

        $billingReversal = BillableEvent::query()->where('reverses_event_id', $charge->id)->sole();
        $this->assertSame('reversal', $billingReversal->entry);
        $this->assertSame(-2000, $billingReversal->list_amount_centavos);
        $this->assertSame('2026-12', $billingReversal->billing_period);
        $this->assertTrue(BillableEvent::query()->whereKey($charge->id)->exists(), 'The charge is never deleted.');

        $registration = ExistingLoanRegistration::query()->findOrFail($loan->registration_id);
        $this->assertSame('voided', $registration->status);
        $this->assertSame($this->admin->id, $registration->updated_by);

        $audit = AuditLog::query()->where('action', 'existing_loan_voided')->sole();
        $this->assertSame(
            "Registered existing loan EXST-00001 voided: its opening position was reversed by journal {$reversal->journal_no}; its registration charge of ₱20.00 was reversed.",
            $audit->description,
        );
        $this->assertSame(['status' => 'ongoing'], $audit->old_values);
    }

    public function test_without_books_the_void_reverses_only_the_charge(): void
    {
        $loan = $this->registered();

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $this->assertSame(0, AccountingJournal::query()->count());
        $this->assertSame(
            'Registered existing loan EXST-00001 voided: no opening position had posted to the books; its registration charge of ₱20.00 was reversed.',
            AuditLog::query()->where('action', 'existing_loan_voided')->sole()->description,
        );
        $this->assertSame(2, BillableEvent::query()->where('loan_id', $loan->id)->count());
    }

    public function test_pledged_collateral_reads_free_after_the_void(): void
    {
        $loan = $this->registered();
        $collateral = Collateral::factory()->create(['borrower_id' => $loan->borrower_id]);
        $loan->collaterals()->attach($collateral->id, ['snapshot_value' => 50000, 'attached_at' => now()]);

        $this->assertSame([$loan->id], array_column($this->getJson("/api/collaterals/{$collateral->id}")->assertOk()->json('data.active_loans'), 'id'));

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $this->assertSame([], $this->getJson("/api/collaterals/{$collateral->id}")->assertOk()->json('data.active_loans'));
        $this->assertDatabaseHas('loan_collaterals', ['loan_id' => $loan->id, 'collateral_id' => $collateral->id]);
    }

    public function test_a_void_dated_in_a_closed_month_is_refused_in_words_and_changes_nothing(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances('2026-06-30');
        $loan = $this->registeredOutsideOpeningBalances();
        $opening = AccountingJournal::query()->where('source', 'existing_loan')->sole();

        $this->getJson('/api/accounting/periods?per_page=100')->assertOk();
        AccountingPeriod::query()->where('code', '2026-12')->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $this->admin->id]);
        $events = BillableEvent::query()->count();

        $message = $this->patchJson("/api/loans/{$loan->id}/void")
            ->assertUnprocessable()
            ->json('errors.date.0');

        $this->assertStringContainsString('is dated Dec 9, 2026, which falls in December 2026 — a period that was closed', $message);
        $this->assertStringContainsString('Reopen it on the Period Closing screen', $message);
        $this->assertSame('ongoing', $loan->fresh()->status);
        $this->assertSame('posted', $opening->fresh()->status);
        $this->assertSame('registered', ExistingLoanRegistration::query()->findOrFail($loan->registration_id)->status);
        $this->assertSame($events, BillableEvent::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'existing_loan_voided')->count());
    }

    public function test_a_payment_recorded_in_lendy_refuses_the_void(): void
    {
        $loan = $this->registered();
        $this->travelTo(Carbon::parse('2026-12-15 09:00', 'Asia/Manila'));
        app(RepaymentService::class)->processRepayment($loan, 1360.0, '2026-12-15', $this->admin);

        $this->assertRefused($loan, 'Existing loan EXST-00001 already has a payment recorded in Lendy, so it can\'t be voided. Correct it with a balance adjustment instead.');
    }

    public function test_a_voided_payment_still_counts_as_activity(): void
    {
        $loan = $this->registered();
        $this->travelTo(Carbon::parse('2026-12-15 09:00', 'Asia/Manila'));
        $service = app(RepaymentService::class);
        $service->processRepayment($loan, 1360.0, '2026-12-15', $this->admin);
        $service->voidRepayment(Repayment::query()->where('loan_id', $loan->id)->sole(), 'Wrong loan', $this->admin);

        $this->assertRefused($loan->fresh(), 'Existing loan EXST-00001 already has a payment recorded in Lendy, so it can\'t be voided. Correct it with a balance adjustment instead.');
    }

    public function test_an_adjustment_and_a_lendy_penalty_refuse_the_void_by_name(): void
    {
        $loan = $this->registered();

        // Period 11 falls due Dec 15; three days' grace, then the first charge.
        $this->travelTo(Carbon::parse('2026-12-20 01:00', 'Asia/Manila'));
        app(RepaymentService::class)->applyPenalties($loan->fresh(), now());
        LoanAdjustment::factory()->create(['loan_id' => $loan->id, 'adjusted_by' => $this->admin->id]);

        $this->assertRefused($loan->fresh(), 'Existing loan EXST-00001 already has an adjustment and a penalty recorded in Lendy, so it can\'t be voided. Correct it with a balance adjustment instead.');
    }

    public function test_a_restructure_naming_it_refuses_the_void(): void
    {
        $loan = $this->registered();
        Loan::factory()->create([
            'borrower_id' => $loan->borrower_id,
            'loan_product_id' => $loan->loan_product_id,
            'branch_id' => $loan->branch_id,
            'status' => 'draft',
            'source_loan_id' => $loan->id,
        ]);

        $this->assertRefused($loan, 'Existing loan EXST-00001 already has a restructure recorded in Lendy, so it can\'t be voided. Correct it with a balance adjustment instead.');
    }

    public function test_it_needs_loans_void(): void
    {
        $loan = $this->registered();
        $clerk = $this->staffWith(['loans:view'], [$this->branch->id]);

        $this->actingAs($clerk)->patchJson("/api/loans/{$loan->id}/void")->assertForbidden();
        $this->assertSame('ongoing', $loan->fresh()->status);
    }

    public function test_a_voided_loan_cant_be_voided_again(): void
    {
        $loan = $this->registered();
        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $this->patchJson("/api/loans/{$loan->id}/void")
            ->assertUnprocessable()
            ->assertJsonPath('errors.loan.0', 'Only a registered existing loan that is still being repaid can be voided.');
        $this->assertSame(2, BillableEvent::query()->where('loan_id', $loan->id)->count());
    }

    public function test_a_released_application_loan_is_still_refused_as_before(): void
    {
        $loan = $this->createReleasedLoan();

        $this->patchJson("/api/loans/{$loan->id}/void")
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', 'Released, ongoing, completed, defaulted, or restructured loans cannot be voided.');
    }

    public function test_a_registered_registration_moves_only_to_voided(): void
    {
        $loan = $this->registered();
        $registration = ExistingLoanRegistration::query()->findOrFail($loan->registration_id);

        $registration->payload = ['member' => []];
        $this->assertGuardRefuses(fn () => $registration->save());

        $registration->refresh();
        $registration->status = ExistingLoanRegistration::STATUS_DRAFT;
        $this->assertGuardRefuses(fn () => $registration->save());

        $registration->refresh();
        $this->assertGuardRefuses(fn () => $registration->delete());
    }

    public function test_the_opening_position_and_its_void_reversal_cant_be_reversed_by_hand(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances('2026-06-30');
        $loan = $this->registeredOutsideOpeningBalances();
        $opening = AccountingJournal::query()->where('source', 'existing_loan')->sole();

        $this->postJson("/api/accounting/journals/{$opening->id}/reverse")
            ->assertUnprocessable()
            ->assertJsonPath('errors.journal.0', 'This entry is a registered existing loan\'s opening position. It is reversed only by voiding the loan, so the loan and the books stay the same.');
        $this->getJson("/api/accounting/journals/{$opening->id}")
            ->assertOk()
            ->assertJsonPath('data.reversible', false)
            ->assertJsonPath('data.not_reversible_reason', 'This entry is a registered existing loan\'s opening position. It is reversed only by voiding the loan, so the loan and the books stay the same.');
        $this->assertSame('posted', $opening->fresh()->status);

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();
        $reversal = AccountingJournal::query()->where('reverses_journal_id', $opening->id)->sole();

        $this->postJson("/api/accounting/journals/{$reversal->id}/reverse")
            ->assertUnprocessable()
            ->assertJsonPath('errors.journal.0', 'This entry reverses a voided existing loan\'s opening position and can\'t be reversed, so the loan and the books stay the same.');

        $listed = collect($this->getJson('/api/accounting/journals?per_page=100')->assertOk()->json('data'))->keyBy('id');
        $this->assertFalse($listed[$opening->id]['reversible']);
        $this->assertFalse($listed[$reversal->id]['reversible']);
    }

    /**
     * A voided loan owes nothing (D1): its periods stay as history, but every
     * owed or due figure reads null, as its registration does
     * (RegistrationPresenter). The contract figures keep their registered
     * values (D2).
     */
    public function test_a_voided_loan_sends_no_owed_or_due_figure_on_the_loan_row(): void
    {
        $loan = $this->registered();
        $before = $this->getJson("/api/loans/{$loan->id}")->assertOk()->json('data');
        $this->assertSame(2720.0, (float) $before['total_outstanding'], 'setup: the registered loan owes its balances');

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $after = $this->getJson("/api/loans/{$loan->id}")->assertOk()->json('data');

        foreach (self::OWED_ON_THE_ROW as $field) {
            $this->assertArrayHasKey($field, $after);
            $this->assertNull($after[$field], "{$field} on GET /loans/{id}");
        }

        $this->assertSame($before['contract_total'], $after['contract_total']);
        $this->assertSame($before['contract_interest'], $after['contract_interest']);
        $this->assertNotNull($after['contract_total']);
    }

    public function test_a_voided_loan_sends_no_owed_or_due_figure_on_the_summary_list_row(): void
    {
        $loan = $this->registered();
        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $row = collect($this->getJson('/api/loans?view=summary&status=void')->assertOk()->json('data'))->firstWhere('id', $loan->id);

        $this->assertNotNull($row);

        foreach ([...array_diff(self::OWED_ON_THE_ROW, ['outstanding_balance', 'restructurable_balance', 'insurance_remaining_balance']), 'next_due_amount', 'insurance_owed'] as $field) {
            $this->assertArrayHasKey($field, $row);
            $this->assertNull($row[$field], "{$field} on GET /loans?view=summary");
        }
    }

    public function test_a_voided_loan_sends_no_owed_or_due_figure_on_its_summary(): void
    {
        $loan = $this->registered();
        $before = $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data');
        $this->assertSame(2720.0, (float) $before['total_outstanding'], 'setup: the registered loan owes its balances');

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $after = $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data');

        foreach ([
            'total_outstanding', 'outstanding_balance', 'outstanding_principal', 'outstanding_interest',
            'outstanding_penalty', 'penalty_amount', 'insurance_owed', 'restructurable_balance',
            'overdue_amount', 'next_due_date', 'next_due_amount', 'payoff_amount',
        ] as $field) {
            $this->assertArrayHasKey($field, $after);
            $this->assertNull($after[$field], "{$field} on GET /loans/{id}/summary");
        }

        $this->assertSame([], $after['advance_presets']);
        $this->assertSame($before['total_paid'], $after['total_paid'], 'What was paid stays history.');
    }

    /**
     * A registered loan owing a premium, on both paths that record one: an insurance premium fee
     * left unpaid (D8, the usual path from a ledger card) and a reconciliation adjustment. Periods
     * are left unpaid, so the loan has late periods and an overdue figure before the void.
     */
    #[DataProvider('premiumOwedPaths')]
    public function test_a_voided_loan_registered_owing_a_premium_shows_no_owed_figure_on_its_balances_tab(string $path): void
    {
        $loan = $this->registeredOwingAPremium($path);

        $before = $this->getJson("/api/loans/{$loan->id}/amortization-balances")->assertOk()->json('data');
        $this->assertSame(150.0, (float) $before['totals']['insurance_owed'], 'setup: the registration records a premium owed');
        $this->assertGreaterThan(0, (float) $before['totals']['overdue'], 'setup: the loan has late periods');
        $this->assertContains(true, array_column($before['periods'], 'is_late'), 'setup: a period is late');

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $after = $this->getJson("/api/loans/{$loan->id}/amortization-balances")->assertOk()->json('data');

        foreach (['insurance_owed', 'balance', 'overdue'] as $field) {
            $this->assertArrayHasKey($field, $after['totals']);
            $this->assertNull($after['totals'][$field], "totals.{$field}");
        }
        $this->assertNotEmpty($after['periods']);
        $this->assertCount(count($before['periods']), $after['periods']);
        foreach ($after['periods'] as $index => $period) {
            $this->assertNull($period['balance'], "period {$period['period_number']} balance");
            $this->assertFalse($period['is_late'], "period {$period['period_number']} is_late");
            $this->assertSame($before['periods'][$index]['principal']['due'], $period['principal']['due'], 'what was due stays history');
            $this->assertSame($before['periods'][$index]['principal']['paid'], $period['principal']['paid'], 'what was paid stays history');
        }

        $summary = $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data');
        $this->assertNull($summary['insurance_owed']);
        $this->assertNull($summary['total_outstanding']);
        $this->assertSame('150.00', $loan->fresh()->insurance_remaining_balance, 'The stored premium owed is unchanged (D2).');
    }

    /** @return array<string, array{string}> */
    public static function premiumOwedPaths(): array
    {
        return [
            'an insurance premium fee left unpaid (D8)' => ['unpaid_fee'],
            'a reconciliation adjustment' => ['adjustment'],
        ];
    }

    public function test_the_list_totals_leave_a_voided_loan_out(): void
    {
        $voided = $this->registered();
        $this->registered(['external_loan_no' => 'OLD-0002', 'confirm_duplicate' => true]);

        $this->assertSame(5440.0, (float) $this->getJson('/api/loans')->assertOk()->json('meta.totals.total_outstanding'), 'setup: both loans owe');

        $this->patchJson("/api/loans/{$voided->id}/void")->assertOk();

        $this->assertSame(2720.0, (float) $this->getJson('/api/loans')->assertOk()->json('meta.totals.total_outstanding'));
        $this->assertSame(2720.0, (float) $this->getJson('/api/loans?view=summary')->assertOk()->json('meta.totals.total_outstanding'));

        $this->getJson('/api/loans?status=void')
            ->assertOk()
            ->assertJsonPath('meta.totals.total_outstanding', 0)
            ->assertJsonPath('meta.totals.overdue_amount', 0)
            ->assertJsonPath('meta.totals.overdue_count', 0);
    }

    /** The full row's owed and due figures (D1). */
    private const OWED_ON_THE_ROW = [
        'total_outstanding', 'outstanding_principal', 'outstanding_balance', 'penalty_amount', 'overdue_amount',
        'current_due', 'next_due_date', 'total_payable', 'restructurable_balance', 'insurance_owed',
        'insurance_remaining_balance',
    ];

    private function assertRefused(Loan $loan, string $sentence): void
    {
        $before = BillableEvent::query()->count();

        $this->patchJson("/api/loans/{$loan->id}/void")
            ->assertUnprocessable()
            ->assertJsonPath('errors.loan.0', $sentence);

        $this->assertNotSame('void', $loan->fresh()->status);
        $this->assertSame('registered', ExistingLoanRegistration::query()->findOrFail($loan->registration_id)->status);
        $this->assertSame($before, BillableEvent::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'existing_loan_voided')->count());
    }

    private function assertGuardRefuses(callable $write): void
    {
        try {
            $write();
        } catch (LogicException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The registration guard let the write through.');
    }

    private function registeredOwingAPremium(string $path): Loan
    {
        /*
         * An unpaid premium fee is collected first by any past payment the replay applies, so
         * that path registers no past payments; the adjustment is applied after the replay, so
         * that path keeps eight paid periods.
         */
        $id = $path === 'unpaid_fee'
            ? $this->draft([], [], [], [['name' => 'Insurance Premium', 'type' => 'insurance_premium', 'amount' => '150.00', 'status' => 'unpaid']])
            : $this->draft([], $this->onTimePayments(8));

        if ($path === 'adjustment') {
            $document = Document::query()->create([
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
            $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
                'component' => 'insurance',
                'recorded' => '150.00',
                'reason' => 'Ledger card shows ₱150.00 of the insurance premium still unpaid.',
                'document_id' => $document->id,
            ])->assertCreated();
        }

        $figures = $this->preview($id)->assertOk()->json('data.figures');
        $this->reconcile($id, [
            'principal' => $figures['outstanding_principal'],
            'interest' => $figures['outstanding_interest'],
            'penalty' => $figures['outstanding_penalty'],
            'insurance' => $figures['insurance_owed'],
        ])->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }

    private function registeredOutsideOpeningBalances(): Loan
    {
        $id = $this->draft(['external_loan_no' => 'OLD-0003']);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        return Loan::query()->findOrFail($this->confirm($id, body: ['in_opening_balances' => false])->assertCreated()->json('data.id'));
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
