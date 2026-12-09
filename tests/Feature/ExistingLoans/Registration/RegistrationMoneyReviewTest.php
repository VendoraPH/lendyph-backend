<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AmortizationSchedule;
use App\Models\BillableEvent;
use App\Models\Borrower;
use App\Models\Document;
use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use App\Models\Fee;
use App\Models\Loan;
use App\Services\ExistingLoans\Registration\RegistrationRegistrar;
use App\Services\ExistingLoans\Registration\RegistrationSecurity;
use App\Services\ExistingLoans\Registration\RegistrationTransaction;
use App\Services\ScheduleAnchor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use PDOException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * W2c's money review: the First Payment Date's day carried into later
 * rebuilds, a Settings fee picked twice, two Confirms naming one first-time
 * co-maker, and catalog amounts that move between Reconcile and Confirm.
 */
class RegistrationMoneyReviewTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    /** Released Jan 10, first paid Feb 28: due on the 28th, ten periods paid. */
    private function registeredOnThe28th(): Loan
    {
        $payments = [];

        foreach (['2026-02-28', '2026-03-28', '2026-04-28', '2026-05-28', '2026-06-28', '2026-07-28', '2026-08-28', '2026-09-28', '2026-10-28', '2026-11-28'] as $i => $date) {
            $payments[] = ['payment_date' => $date, 'amount' => '1360.00', 'method' => 'cash', 'reference_number' => 'OR-'.(2001 + $i)];
        }

        $id = $this->draft(['date_released' => '2026-01-10', 'first_payment_date' => '2026-02-28'], $payments);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }

    public function test_a_registered_loan_stores_the_first_payment_dates_day_as_its_anchor(): void
    {
        $loan = $this->registeredOnThe28th();

        $this->assertSame(28, (int) $loan->schedule_anchor_day);
        $this->assertSame(28, ScheduleAnchor::dayFor($loan));

        // Without a First Payment Date, the release date's day.
        $plain = $this->registered(['external_loan_no' => 'OLD-0002']);
        $this->assertSame(15, (int) $plain->schedule_anchor_day);

        // Every other loan reads its start day, as before.
        $native = $this->createReleasedLoan();
        $this->assertNull($native->fresh()->schedule_anchor_day);
        $this->assertSame($native->fresh()->start_date->day, ScheduleAnchor::dayFor($native->fresh()));
    }

    public function test_a_term_extension_rebuilds_a_registered_loan_on_its_first_payment_day(): void
    {
        $loan = $this->registeredOnThe28th();

        $id = $this->postJson("/api/loans/{$loan->id}/adjustments", [
            'adjustment_type' => 'term_extension',
            'new_values' => ['additional_terms' => 2],
            'description' => 'Extend the term',
        ])->assertCreated()->json('data.id');
        $this->patchJson("/api/loan-adjustments/{$id}/approve")->assertOk();
        $this->patchJson("/api/loan-adjustments/{$id}/apply")->assertOk();

        $open = AmortizationSchedule::query()->where('loan_id', $loan->id)->where('period_number', '>', 10)
            ->whereNull('closed_by_adjustment_id')->orderBy('period_number')->pluck('due_date')
            ->map(fn ($date): string => $date->toDateString())->all();

        $this->assertNotEmpty($open);
        $this->assertSame([28], array_values(array_unique(array_map(fn (string $date): int => (int) substr($date, 8, 2), $open))));
    }

    /**
     * A loan registered with no past payments, so a rebuild starts from the
     * beginning: twelve ₱1,000.00 + ₱360.00 periods, the first unpaid.
     */
    private function registeredUnpaid(string $released, ?string $firstPayment): Loan
    {
        $details = ['date_released' => $released] + ($firstPayment === null ? [] : ['first_payment_date' => $firstPayment]);
        $id = $this->draft($details, payments: []);
        $this->reconcile($id, ['principal' => '12000.00', 'interest' => '4320.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }

    /** @return list<string> the due dates of the periods numbered after `$after` */
    private function rebuiltDueDates(Loan $loan, int $after): array
    {
        return AmortizationSchedule::query()->where('loan_id', $loan->id)->where('period_number', '>', $after)
            ->orderBy('period_number')->pluck('due_date')
            ->map(fn ($date): string => $date->toDateString())->all();
    }

    /** @param  array<string, mixed>  $body */
    private function applyAdjustment(Loan $loan, array $body): void
    {
        $id = $this->postJson("/api/loans/{$loan->id}/adjustments", $body)->assertCreated()->json('data.id');
        $this->patchJson("/api/loan-adjustments/{$id}/approve")->assertOk();
        $this->patchJson("/api/loan-adjustments/{$id}/apply")->assertOk();
    }

    public function test_a_rebuild_from_the_start_keeps_a_first_due_date_in_the_release_month(): void
    {
        // Released Nov 5, first paid Nov 30: due on the 30th, capped at a
        // shorter month's end.
        $loan = $this->registeredUnpaid('2026-11-05', '2026-11-30');

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'term_extension',
            'new_values' => ['additional_terms' => 2],
            'description' => 'Extend the term',
        ]);

        // No period was paid, so the whole schedule is made again.
        $dates = $this->rebuiltDueDates($loan, 0);
        $this->assertCount(14, $dates);
        $this->assertSame(['2026-11-30', '2026-12-30', '2027-01-30', '2027-02-28', '2027-03-30'], array_slice($dates, 0, 5));
        $this->assertSame('2027-12-30', $dates[13]);
    }

    public function test_a_rebuild_from_the_start_keeps_a_first_due_date_more_than_a_month_after_release(): void
    {
        // Released Oct 5, first paid Dec 5.
        $loan = $this->registeredUnpaid('2026-10-05', '2026-12-05');

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'restructure',
            'new_values' => ['term' => 12],
            'description' => 'Reschedule the outstanding balance',
        ]);

        $dates = $this->rebuiltDueDates($loan, 0);
        $this->assertCount(12, $dates);
        $this->assertSame(['2026-12-05', '2027-01-05', '2027-02-05'], array_slice($dates, 0, 3));
        $this->assertSame('2027-11-05', $dates[11]);
    }

    /**
     * Released Jan 5 with no First Payment Date, but Step 4 moves every due
     * date to the 15th (Feb 15, 2026 to Jan 15, 2027); nothing paid.
     */
    private function registeredOnStep4sFifteenth(): Loan
    {
        $id = $this->draft(['date_released' => '2026-01-05'], payments: []);
        $rows = [];

        for ($i = 0; $i < 12; $i++) {
            $rows[] = [
                'period_number' => $i + 1,
                'due_date' => Carbon::parse('2026-02-15')->addMonthsNoOverflow($i)->toDateString(),
                'principal_due' => '1000.00',
                'interest_due' => '360.00',
            ];
        }

        $this->step($id, 'schedule', ['rows' => $rows])->assertOk();
        $this->reconcile($id, ['principal' => '12000.00', 'interest' => '4320.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }

    public function test_the_anchor_is_the_registered_schedules_first_due_day_after_step_4_edits(): void
    {
        $loan = $this->registeredOnStep4sFifteenth();
        $this->assertSame(15, (int) $loan->schedule_anchor_day);

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'term_extension',
            'new_values' => ['additional_terms' => 2],
            'description' => 'Extend the term',
        ]);

        $dates = $this->rebuiltDueDates($loan, 0);
        $this->assertCount(14, $dates);
        $this->assertSame(['2026-02-15', '2026-03-15', '2026-04-15'], array_slice($dates, 0, 3));
        $this->assertSame('2027-03-15', $dates[13]);
    }

    public function test_a_first_row_on_the_31st_anchors_on_the_31st_capped_in_short_months(): void
    {
        $loan = $this->registeredUnpaid('2026-10-05', '2026-10-31');
        $this->assertSame(31, (int) $loan->schedule_anchor_day);

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'term_extension',
            'new_values' => ['additional_terms' => 1],
            'description' => 'Extend the term',
        ]);

        $this->assertSame(
            ['2026-10-31', '2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'],
            array_slice($this->rebuiltDueDates($loan, 0), 0, 7),
        );
    }

    public function test_a_restructure_in_place_keeps_the_registered_anchor(): void
    {
        $loan = $this->registeredOnStep4sFifteenth();

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'restructure',
            'new_values' => ['term' => 12],
            'description' => 'Reschedule the outstanding balance',
        ]);

        $dates = $this->rebuiltDueDates($loan, 0);
        $this->assertCount(12, $dates);
        $this->assertSame([15], array_values(array_unique(array_map(fn (string $date): int => (int) substr($date, 8, 2), $dates))));
        $this->assertSame('2026-02-15', $dates[0]);
    }

    public function test_a_balance_adjustment_leaves_every_due_date_as_registered(): void
    {
        $loan = $this->registeredOnStep4sFifteenth();
        $before = $this->rebuiltDueDates($loan, 0);

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'balance_adjustment',
            'new_values' => ['target_principal_balance' => 11000, 'reason' => 'Agreed settlement'],
            'description' => 'Reduce the balance',
        ]);

        $this->assertSame($before, $this->rebuiltDueDates($loan, 0));
    }

    public function test_figures_confirmed_before_deductions_were_recorded_still_confirm(): void
    {
        $id = $this->draft();
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        // As a draft reconciled before the deductions joined the figures.
        $registration = ExistingLoanRegistration::query()->findOrFail($id);
        $figures = $registration->confirmed_figures;
        unset($figures['total_deductions']);
        $registration->forceFill(['confirmed_figures' => $figures])->saveQuietly();

        $this->confirm($id)->assertCreated();
    }

    public function test_downward_principal_and_interest_adjustments_reconcile_confirm_and_open_the_loan_at_them(): void
    {
        $id = $this->draft();
        $document = $this->ledgerCard();

        foreach (['principal' => ['1900.00', '-100.00'], 'interest' => ['650.50', '-69.50']] as $component => [$recorded, $difference]) {
            $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
                'component' => $component,
                'recorded' => $recorded,
                'reason' => 'The ledger card shows a payment the schedule never received.',
                'document_id' => $document->id,
            ])->assertCreated()->assertJsonPath('data.difference', $difference);
        }

        $preview = $this->preview($id)->assertOk();
        $this->assertSame('1900.00', $preview->json('data.figures.outstanding_principal'));
        $this->assertSame('650.50', $preview->json('data.figures.outstanding_interest'));

        $this->reconcile($id, [...$this->matchingRecord(), 'principal' => '1900.00', 'interest' => '650.50'])->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $summary = $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data');
        $this->assertEquals(1900.0, $summary['outstanding_principal']);
        $this->assertEquals(650.5, $summary['outstanding_interest']);
        $this->assertEquals(2550.5, $summary['total_outstanding']);
        $confirmed = ExistingLoanRegistration::query()->findOrFail($id)->confirmed_figures;
        $this->assertSame('1900.00', $confirmed['outstanding_principal']);
        $this->assertSame('2550.50', $confirmed['total_outstanding']);
    }

    public function test_a_reduction_on_a_balance_already_at_zero_is_refused_in_words_never_skipped(): void
    {
        $id = $this->draft();

        // As a step changed after the adjustment was documented leaves it:
        // Lendy's penalty is ₱0.00, and the record lowers it by ₱50.00.
        ExistingLoanAdjustment::query()->create([
            'registration_id' => $id,
            'component' => 'penalty',
            'computed' => '50.00',
            'recorded' => '0.00',
            'difference' => '-50.00',
            'reason' => 'The ledger card shows the penalty waived.',
            'document_id' => $this->ledgerCard()->id,
            'approved_by' => $this->admin->id,
        ]);

        $message = 'Lendy\'s unpaid penalty is already ₱0.00, so it can\'t be lowered by ₱50.00. Check the payments and the schedule, then record the adjustment again.';
        $this->preview($id)->assertUnprocessable()->assertJsonPath('errors.component.0', $message);
        $this->reconcile($id, $this->matchingRecord())->assertUnprocessable()->assertJsonPath('errors.component.0', $message);
        $this->confirm($id)->assertUnprocessable();
        $this->assertSame(0, Loan::query()->where('registration_id', $id)->count());
    }

    public function test_a_first_row_capped_at_month_end_anchors_on_the_schedules_largest_day(): void
    {
        // Released Jan 31, no First Payment Date: Feb 28, then the 31st, capped.
        $loan = $this->registeredUnpaid('2026-01-31', null);
        $this->assertSame(31, (int) $loan->schedule_anchor_day);

        $this->applyAdjustment($loan, [
            'adjustment_type' => 'term_extension',
            'new_values' => ['additional_terms' => 1],
            'description' => 'Extend the term',
        ]);

        $this->assertSame(
            ['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30'],
            array_slice($this->rebuiltDueDates($loan, 0), 0, 5),
        );
    }

    public function test_a_reduction_to_exactly_zero_is_accepted(): void
    {
        $id = $this->draft();

        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
            'component' => 'interest',
            'recorded' => '0.00',
            'reason' => 'The ledger card shows the interest waived in full.',
            'document_id' => $this->ledgerCard()->id,
        ])->assertCreated()->assertJsonPath('data.difference', '-720.00');

        $this->assertSame('0.00', $this->preview($id)->assertOk()->json('data.figures.outstanding_interest'));
        $this->reconcile($id, [...$this->matchingRecord(), 'interest' => '0.00'])->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
        $this->assertEquals(0.0, $this->getJson("/api/loans/{$loan->id}/summary")->assertOk()->json('data.outstanding_interest'));
    }

    public function test_an_insurance_reduction_below_zero_is_refused_in_words(): void
    {
        $id = $this->draft();

        ExistingLoanAdjustment::query()->create([
            'registration_id' => $id,
            'component' => 'insurance',
            'computed' => '75.00',
            'recorded' => '0.00',
            'difference' => '-75.00',
            'reason' => 'The ledger card shows the premium settled.',
            'document_id' => $this->ledgerCard()->id,
            'approved_by' => $this->admin->id,
        ]);

        $this->preview($id)->assertUnprocessable()->assertJsonPath(
            'errors.component.0',
            'Lendy\'s insurance premium owed is already ₱0.00, so it can\'t be lowered by ₱75.00. Check the payments and the schedule, then record the adjustment again.',
        );
        $this->confirm($id)->assertUnprocessable();
    }

    private function ledgerCard(): Document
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

    public function test_the_same_settings_fee_cant_be_picked_twice(): void
    {
        $fee = Fee::factory()->create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 250]);
        $id = $this->draft();

        $this->step($id, 'fees', ['items' => [
            ['fee_id' => $fee->id, 'status' => 'deducted'],
            ['fee_id' => $fee->id, 'status' => 'paid_separately'],
        ]])
            ->assertUnprocessable()
            ->assertJsonFragment(['items.1.fee_id' => ['Each fee from Settings → Fees can be picked only once.']]);
    }

    public function test_two_confirms_creating_one_co_maker_record_answer_409_in_words(): void
    {
        $raced = new UniqueConstraintViolationException('mysql', 'insert into co_makers', [], new PDOException('Duplicate entry'));
        $raced->index = RegistrationSecurity::CO_MAKER_MEMBER_INDEX;

        $this->assertSame('co_makers_member_borrower_id_unique', RegistrationSecurity::CO_MAKER_MEMBER_INDEX);

        try {
            RegistrationTransaction::run(fn () => throw $raced);
            $this->fail('A raced co-maker record must answer 409.');
        } catch (HttpResponseException $conflict) {
            $this->assertSame(409, $conflict->getResponse()->getStatusCode());
            $this->assertSame(RegistrationRegistrar::BUSY, $conflict->getResponse()->getData(true)['message']);
        }
    }

    public function test_a_catalog_amount_that_moved_after_reconciling_is_caught_at_confirm(): void
    {
        $fee = Fee::factory()->create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 250]);
        $id = $this->draft(fees: [['fee_id' => $fee->id, 'status' => 'deducted']]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $fee->update(['value' => 300]);
        $loans = Loan::query()->count();
        $events = BillableEvent::query()->count();

        $this->confirm($id)->assertConflict()
            ->assertJsonPath('message', RegistrationRegistrar::DEDUCTIONS_CHANGED);

        $this->assertSame($loans, Loan::query()->count());
        $this->assertSame($events, BillableEvent::query()->count());
        $this->assertFalse($this->preview($id)->json('data.reconciliation.confirmed'));
    }
}
