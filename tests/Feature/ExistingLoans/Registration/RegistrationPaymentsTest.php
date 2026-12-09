<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\Repayment;
use App\Services\RepaymentService;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Plan §7.1, payments and penalties tests 4–6 (D3, D5): past payments are
 * allocated by the real engine in its own order, only between the release
 * date and the as-of date, and no penalty is computed before the as-of date.
 */
class RegistrationPaymentsTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_it_allocates_partial_advance_late_and_multi_period_payments_in_the_engines_order(): void
    {
        $this->product->update(['penalty_rate' => 0]);

        $payments = [
            ['payment_date' => '2026-02-15', 'amount' => '1360.00', 'method' => 'cash'],
            // Partial: period 2's interest, then part of its principal.
            ['payment_date' => '2026-03-15', 'amount' => '500.00', 'method' => 'cash'],
            // Late and multi-period: the rest of period 2, all of period 3 and
            // period 4's interest.
            ['payment_date' => '2026-05-20', 'amount' => '2580.00', 'method' => 'bank_transfer', 'reference_number' => 'BT-77'],
            // Advance: the rest of period 4, then periods 5 and 6 before they fall due.
            ['payment_date' => '2026-06-10', 'amount' => '3720.00', 'method' => 'gcash', 'reference_number' => 'GC-9'],
        ];

        // The twin: the same loan released in Lendy, paid through Record
        // Payment's own service on the same dates.
        $this->travelTo(Carbon::parse('2026-01-15 09:00', 'Asia/Manila'));
        $twin = $this->createReleasedLoan([
            'product' => ['interest_rate' => 3.0, 'term' => 12, 'max_term' => 24, 'penalty_rate' => 0],
            'principal_amount' => 12000,
        ]);

        foreach ($payments as $payment) {
            $this->travelTo(Carbon::parse($payment['payment_date'].' 09:00', 'Asia/Manila'));
            app(RepaymentService::class)->processRepayment($twin, (float) $payment['amount'], $payment['payment_date'], $this->admin);
        }

        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Asia/Manila'));

        $id = $this->draft(payments: $payments);
        $preview = $this->preview($id)->assertOk();

        $receipts = Repayment::query()->where('loan_id', $twin->id)->orderBy('id')->get();
        $this->assertCount(4, $receipts);

        foreach ($receipts as $i => $receipt) {
            $this->assertSame(number_format((float) $receipt->principal_applied, 2, '.', ''), $preview->json("data.payments.{$i}.principal_applied"), "payment {$i} principal");
            $this->assertSame(number_format((float) $receipt->interest_applied, 2, '.', ''), $preview->json("data.payments.{$i}.interest_applied"), "payment {$i} interest");
            $this->assertSame(number_format((float) $receipt->penalty_applied, 2, '.', ''), $preview->json("data.payments.{$i}.penalty_applied"), "payment {$i} penalty");
            $this->assertSame(number_format((float) $receipt->overpayment, 2, '.', ''), $preview->json("data.payments.{$i}.overpayment"), "payment {$i} overpayment");
        }

        // The partial payment: interest first, then principal.
        $this->assertSame('360.00', $preview->json('data.payments.1.interest_applied'));
        $this->assertSame('140.00', $preview->json('data.payments.1.principal_applied'));
        $this->assertSame([2], array_column($preview->json('data.payments.1.allocations'), 'period_number'));
        $this->assertSame([2, 3, 4], array_column($preview->json('data.payments.2.allocations'), 'period_number'));
        $this->assertSame([4, 5, 6], array_column($preview->json('data.payments.3.allocations'), 'period_number'));

        $twinPeriods = $twin->amortizationSchedules()->orderBy('period_number')->get();

        foreach ($preview->json('data.periods') as $i => $period) {
            $this->assertSame(number_format((float) $twinPeriods[$i]->principal_paid, 2, '.', ''), $period['principal_paid']);
            $this->assertSame(number_format((float) $twinPeriods[$i]->interest_paid, 2, '.', ''), $period['interest_paid']);
        }

        $this->assertSame('6000.00', $preview->json('data.figures.outstanding_principal'));
        $this->assertSame('2160.00', $preview->json('data.figures.outstanding_interest'));
    }

    public function test_it_refuses_a_historical_payment_before_the_release_date_or_after_the_as_of_date(): void
    {
        $id = $this->draft(payments: []);

        $this->step($id, 'payments', ['payments' => [
            ['payment_date' => '2026-01-14', 'amount' => '100.00', 'method' => 'cash'],
        ], 'penalties' => []])->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors): bool => $errors['payments.0.payment_date'][0] === 'The payment date can\'t be before the loan was released (Jan 15, 2026).');

        $this->step($id, 'payments', ['payments' => [
            ['payment_date' => '2026-12-10', 'amount' => '100.00', 'method' => 'cash'],
        ], 'penalties' => []])->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors): bool => $errors['payments.0.payment_date'][0] === 'The payment date can\'t be after the balances-as-of date (Dec 9, 2026). Record later payments in Lendy with Record Payment.');

        $this->step($id, 'payments', ['payments' => [
            ['payment_date' => '2026-02-15', 'amount' => '0.00', 'method' => 'cash'],
            ['payment_date' => '2026-02-15', 'amount' => '10.005', 'method' => 'cash'],
        ], 'penalties' => []])->assertUnprocessable()
            ->assertJsonValidationErrors(['payments.0.amount', 'payments.1.amount']);
    }

    public function test_it_computes_no_penalty_before_the_as_of_date_and_allocates_entered_historical_penalties(): void
    {
        // Penalty 2% a month with 3 days' grace: period 2 (due Mar 15) is paid
        // late, and periods 3 to 10 are never paid before Dec 9.
        $id = $this->draft(
            payments: [
                ['payment_date' => '2026-02-15', 'amount' => '1360.00', 'method' => 'cash'],
                ['payment_date' => '2026-04-10', 'amount' => '1410.00', 'method' => 'cash'],
            ],
            penalties: [
                ['period_number' => 2, 'charged_on' => '2026-03-19', 'amount' => '50.00', 'remarks' => 'Late charge per ledger card'],
            ],
        );

        $preview = $this->preview($id)->assertOk();

        $this->assertSame('50.00', $preview->json('data.payments.1.penalty_applied'));
        $this->assertSame('360.00', $preview->json('data.payments.1.interest_applied'));
        $this->assertSame('1000.00', $preview->json('data.payments.1.principal_applied'));

        foreach ($preview->json('data.periods') as $period) {
            $expected = $period['period_number'] === 2 ? '50.00' : '0.00';
            $this->assertSame($expected, $period['penalty_due'], "period {$period['period_number']}");
        }

        $this->assertSame('0.00', $preview->json('data.figures.outstanding_penalty'));
        $this->assertSame('50.00', $preview->json('data.figures.penalty_paid'));

        // A penalty dated before its period fell due is refused.
        $this->step($id, 'payments', [
            'payments' => [],
            'penalties' => [['period_number' => 3, 'charged_on' => '2026-04-01', 'amount' => '20.00']],
        ])->assertUnprocessable()->assertJsonValidationErrors('penalties.0.charged_on');
    }
}
