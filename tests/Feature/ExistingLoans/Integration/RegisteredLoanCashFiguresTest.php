<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\Loan;
use App\Models\Repayment;
use App\Services\Amla\Events\Sources\LoanReleases;
use App\Services\Amla\Events\Sources\Repayments;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * Plan §6.1 and §7.1 test 16 (D2): a registered existing loan's past payments
 * are not `repayments`, so registering one changes no cash, collection,
 * income or AMLA figure, and no receipt lists them. The loan's own Payment
 * History lists them, marked `historical`.
 */
class RegisteredLoanCashFiguresTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    /**
     * Every figure registering must leave alone, by GET path. Collection by
     * due date runs to the as-of date: the loan's later periods are Lendy's
     * own dues and count like any loan's.
     */
    private const UNCHANGED = [
        '/api/reports/daily-collection?date_from=2026-01-01&date_to=2026-12-09',
        '/api/reports/daily-collection?date_from=2026-12-09&date_to=2026-12-09',
        '/api/reports/collection-efficiency?date_from=2026-01-01&date_to=2026-12-09',
        '/api/reports/cash-flow?date_from=2026-01-01&date_to=2026-12-31',
        '/api/reports/income?date_from=2026-01-01&date_to=2026-12-31',
        '/api/reports/income/by-loan?date_from=2026-01-01&date_to=2026-12-31',
        '/api/reports/repayments?date_from=2026-01-01&date_to=2026-12-31',
        '/api/repayments',
        '/api/dashboard/collections-trend?period=year',
        '/api/dashboard/daily-dues?date=2026-03-15',
        '/api/dashboard/daily-dues?date=2026-06-15',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_registering_changes_no_cash_collection_income_or_amla_figure(): void
    {
        // One Lendy loan with a payment, so every figure has something in it.
        $lendy = $this->createReleasedLoan();
        $this->postJson("/api/loans/{$lendy->id}/repayments", ['payment_date' => '2026-12-09', 'amount_paid' => 500, 'method' => 'cash'])->assertCreated();

        $before = $this->figures();
        $amlaBefore = [app(LoanReleases::class)->rows()->count(), app(Repayments::class)->rows()->count()];
        $statsBefore = $this->getJson('/api/dashboard/stats')->assertOk()->json('data');

        // A deducted processing fee, from the old books: never income here.
        $id = $this->draft(fees: [['name' => 'Processing Fee', 'type' => 'processing_fee', 'amount' => '120.00', 'status' => 'deducted']]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $this->assertSame(0, Repayment::query()->where('loan_id', $loan->id)->count());

        foreach ($this->figures() as $path => $figures) {
            $this->assertEquals($before[$path], $figures, "{$path} changed when the loan was registered.");
        }

        // Its first period after the as-of date is a due like any other.
        $this->assertSame(1360.0, (float) $this->getJson('/api/reports/daily-collection?date_from=2026-12-15&date_to=2026-12-15')->json('data.total_due'));

        $this->assertSame($amlaBefore, [app(LoanReleases::class)->rows()->count(), app(Repayments::class)->rows()->count()], 'AMLA sees no release and no payment.');

        // The dashboard's collected figures are unchanged.
        $stats = $this->getJson('/api/dashboard/stats')->assertOk()->json('data');
        foreach (['total_collected', 'insurance_collected', 'total_collected_mtd'] as $key) {
            $this->assertEquals($statsBefore[$key], $stats[$key], $key);
        }
        $this->assertEquals($statsBefore['sparklines']['collected'], $stats['sparklines']['collected']);
    }

    public function test_a_past_payment_made_in_advance_is_no_collection_and_a_lendy_payment_counts_in_full(): void
    {
        // As of Dec 9: ten periods paid on time, and ₱500.00 paid on Dec 5,
        // before Lendy, towards period 11 (due Dec 15): its ₱360.00 interest
        // and ₱140.00 of its principal.
        $id = $this->draft(payments: [
            ...$this->onTimePayments(10),
            ['payment_date' => '2026-12-05', 'amount' => '500.00', 'method' => 'cash', 'reference_number' => 'OR-2001'],
        ]);
        $this->reconcile($id, ['principal' => '1860.00', 'interest' => '360.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $this->travelTo(now()->setDate(2026, 12, 15));

        // Lendy asks only the ₱860.00 left, and nothing is collected yet.
        $report = $this->getJson('/api/reports/daily-collection?date_from=2026-12-15&date_to=2026-12-15')->assertOk()->json('data');
        $this->assertEquals(860, $report['total_due']);
        $this->assertEquals(0, $report['total_collected']);
        $this->assertSame(['collected' => 0, 'partial' => 0, 'pending' => 1], $report['counts']);

        $dues = $this->getJson('/api/dashboard/daily-dues?date=2026-12-15')->assertOk()->json();
        $row = collect($dues['data'])->firstWhere('loan_id', $loan->id);
        $this->assertEquals(860, $row['amount_due']);
        $this->assertEquals(0, $row['amount_collected']);
        $this->assertSame('pending', $row['status']);

        // A Lendy payment of the rest on its due date counts in full.
        $this->postJson("/api/loans/{$loan->id}/repayments", ['payment_date' => '2026-12-15', 'amount_paid' => 860, 'method' => 'cash'])->assertCreated();

        $report = $this->getJson('/api/reports/daily-collection?date_from=2026-12-15&date_to=2026-12-15')->assertOk()->json('data');
        $this->assertEquals(860, $report['total_due']);
        $this->assertEquals(860, $report['total_collected']);
        $this->assertEquals(100, $report['collection_rate']);
        $this->assertEquals(860, $report['total_received']);

        $efficiency = $this->getJson('/api/reports/collection-efficiency?date_from=2026-12-15&date_to=2026-12-15')->assertOk()->json('data');
        $this->assertEquals(860, $efficiency['total_due']);
        $this->assertEquals(860, $efficiency['total_collected']);

        $row = collect($this->getJson('/api/dashboard/daily-dues?date=2026-12-15')->assertOk()->json('data'))->firstWhere('loan_id', $loan->id);
        $this->assertEquals(860, $row['amount_collected']);
        $this->assertSame('collected', $row['status']);
    }

    public function test_the_loans_payment_history_lists_the_past_payments_and_receipts_never_do(): void
    {
        $loan = $this->registeredWithHistory();
        $this->travelTo(now()->addDays(3));
        $receipt = $this->postJson("/api/loans/{$loan->id}/repayments", [
            'payment_date' => now()->toDateString(), 'amount_paid' => 1500, 'method' => 'cash',
        ])->assertCreated()->json('data');

        $history = $this->getJson("/api/loans/{$loan->id}/repayments")->assertOk();

        // Lendy's receipts, as before, each marked not historical.
        $this->assertSame([$receipt['id']], array_column($history->json('data'), 'id'));
        $this->assertFalse($history->json('data.0.historical'));

        // The past payments, oldest first, on their own dates.
        $past = $history->json('historical_payments');
        $this->assertSame(['2026-02-15', '2026-04-10', '2026-05-20'], array_column($past, 'payment_date'));
        $this->assertSame([true, true, true], array_column($past, 'historical'));
        $this->assertSame(['OR-1001', 'GC-77', 'OR-1003'], array_column($past, 'reference_number'));
        $this->assertSame(['Cash', 'GCash', 'Cash'], array_column($past, 'method_label'));
        $this->assertSame('1600.00', $past[0]['amount']);
        $this->assertSame(['1000.00', '360.00', '0.00', '240.00', '0.00'], [
            $past[0]['principal_applied'], $past[0]['interest_applied'], $past[0]['penalty_applied'], $past[0]['insurance_applied'], $past[0]['overpayment'],
        ]);
        $this->assertSame('Recorded at registration', $past[0]['label']);

        // The Payments list page (cash receipts) lists only the receipt.
        $all = $this->getJson('/api/repayments?per_page=100')->assertOk()->json('data');
        $this->assertSame([$receipt['id']], array_values(array_filter(array_column($all, 'id'), fn ($id) => in_array($id, [$receipt['id']], true))));
        $this->assertCount(1, array_filter($all, fn (array $row): bool => ($row['loan_id'] ?? $row['loan']['id'] ?? null) === $loan->id));

        // A Lendy loan's history has no past payments.
        $lendy = $this->createReleasedLoan();
        $this->assertSame([], $this->getJson("/api/loans/{$lendy->id}/repayments")->assertOk()->json('historical_payments'));
    }

    /**
     * Each path's answer, without the time it was generated.
     *
     * @return array<string, mixed>
     */
    private function figures(): array
    {
        $figures = [];

        foreach (self::UNCHANGED as $path) {
            $body = $this->getJson($path)->assertOk()->json();
            array_walk_recursive($body, function (&$value, $key): void {
                if (in_array($key, ['generated_at', 'as_of', 'timestamp'], true)) {
                    $value = null;
                }
            });
            $figures[$path] = $body;
        }

        return $figures;
    }
}
