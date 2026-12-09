<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AmortizationSchedule;
use App\Models\BillableEvent;
use App\Models\Fee;
use App\Models\Loan;
use App\Services\ExistingLoans\Registration\RegistrationRegistrar;
use App\Services\ExistingLoans\Registration\RegistrationSecurity;
use App\Services\ExistingLoans\Registration\RegistrationTransaction;
use App\Services\ScheduleAnchor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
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
    private function registeredUnpaid(string $released, string $firstPayment): Loan
    {
        $id = $this->draft(['date_released' => $released, 'first_payment_date' => $firstPayment], payments: []);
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
