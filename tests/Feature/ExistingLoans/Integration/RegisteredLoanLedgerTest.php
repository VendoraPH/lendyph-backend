<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\HistoricalPayment;
use App\Models\Loan;
use App\Services\PaidBeforeLendy;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * Plan §6.1 and §7.1 test 17: a registered existing loan's Ledger, Statement
 * of Account and member Ledger list its history on its own dates, titled
 * "Recorded at registration", then the reconciliation adjustments, then
 * Lendy's own activity; Debit − Credit = Outstanding, and Total Paid holds the
 * past payments (PaidBeforeLendy).
 */
class RegisteredLoanLedgerTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_the_ledger_lists_the_history_on_its_dates_then_the_reconciliation_then_lendys_activity(): void
    {
        $loan = $this->registeredWithHistory();

        $this->travelTo(now()->addDays(3));
        $this->postJson("/api/loans/{$loan->id}/repayments", [
            'payment_date' => now()->toDateString(), 'amount_paid' => 1500, 'method' => 'cash',
        ])->assertCreated();

        $ledger = $this->getJson("/api/loans/{$loan->id}/ledger")->assertOk()->json('data');
        $rows = $ledger['rows'];

        $this->assertSame(
            [
                ['2026-01-15', 'release', 'Loan released'],
                ['2026-02-15', 'historical_payment', 'Recorded at registration: payment OR-1001'],
                ['2026-03-19', 'historical_penalty', 'Recorded at registration: late penalty, period 2'],
                ['2026-04-10', 'historical_payment', 'Recorded at registration: payment GC-77'],
                ['2026-05-20', 'historical_payment', 'Recorded at registration: payment OR-1003'],
                ['2026-12-09', 'reconciliation_adjustment', 'Reconciliation adjustment at registration: Unpaid Penalty'],
                ['2026-12-09', 'reconciliation_adjustment', 'Reconciliation adjustment at registration: Principal Balance'],
                ['2026-12-12', 'repayment', $rows[7]['description']],
            ],
            array_map(fn (array $row): array => [$row['date'], $row['kind'], $row['description']], $rows),
        );
        $this->assertStringStartsWith('Payment RCP-', $rows[7]['description']);

        // The release: the principal and the schedule's interest before any adjustment.
        $this->assertSame([12000.0, 4320.0], [(float) $rows[0]['principal'], (float) $rows[0]['interest']]);

        // A past payment: its parts, method and reference, marked historical.
        $first = $rows[1];
        $this->assertTrue($first['historical']);
        $this->assertSame([1000.0, 360.0, 0.0, 240.0], [(float) $first['principal'], (float) $first['interest'], (float) $first['penalty'], (float) $first['insurance']]);
        $this->assertSame('cash', $first['payment_method']);
        $this->assertSame('Cash', $first['payment_method_label']);
        $this->assertSame('OR-1001', $first['reference_number']);
        $this->assertSame(1600.0, (float) $first['amount_paid']);
        $this->assertNull($first['repayment_id']);
        $this->assertSame(HistoricalPayment::query()->where('loan_id', $loan->id)->where('sequence', 1)->value('id'), $first['historical_payment_id']);
        $this->assertSame('GCash', $rows[3]['payment_method_label']);

        // The recorded penalty, a charge on its own date.
        $this->assertTrue($rows[2]['historical']);
        $this->assertSame(50.0, (float) $rows[2]['penalty']);

        // The reconciliation: each component's signed change.
        $this->assertSame(30.0, (float) $rows[5]['penalty']);
        $this->assertSame(100.0, (float) $rows[6]['principal']);
        $this->assertSame(
            [9100.0, 3240.0, 30.0],
            [(float) $rows[6]['balances']['principal'], (float) $rows[6]['balances']['interest'], (float) $rows[6]['balances']['penalty']],
            'After the reconciliation the balances are the opening position.',
        );

        // No line was needed to reach the schedule, and the closing is the summary's.
        $this->assertNotContains('Balance restated to the schedule', array_column($rows, 'description'));
        $summary = $this->getJson("/api/loans/{$loan->id}/summary")->json('data');
        $this->assertSame($this->centavos($summary['outstanding_principal']), $this->centavos($ledger['closing']['principal']));
        $this->assertSame($this->centavos($summary['outstanding_interest']), $this->centavos($ledger['closing']['interest']));
        $this->assertSame($this->centavos($summary['outstanding_penalty']), $this->centavos($ledger['closing']['penalty']));
        $last = end($rows);
        $this->assertSame($ledger['closing']['principal'], $last['balances']['principal']);
        $this->assertSame($ledger['closing']['penalty'], $last['balances']['penalty']);
    }

    public function test_the_statement_lists_the_same_lines_and_debit_less_credit_is_what_is_owed(): void
    {
        $loan = $this->registeredWithHistory();

        $statement = $this->getJson("/api/reports/statement-of-account/{$loan->id}")->assertOk()->json('data');
        $lines = $statement['transactions'];

        $this->assertSame(
            ['release', 'charge', 'historical_payment', 'charge', 'historical_payment', 'historical_payment', 'adjustment', 'adjustment'],
            array_column($lines, 'type'),
        );
        $this->assertSame('insurance_debit', $lines[1]['kind']);
        $this->assertSame(240.0, (float) $lines[1]['debit'], 'The premium owed at release, collected by the first past payment.');

        $payment = $lines[2];
        $this->assertSame('2026-02-15', $payment['date']);
        $this->assertSame('Recorded at registration: payment OR-1001', $payment['description']);
        $this->assertSame('Cash', $payment['payment_method']);
        $this->assertSame('OR-1001', $payment['reference_number']);
        $this->assertNull($payment['receipt_number']);
        $this->assertSame(1600.0, (float) $payment['credit']);
        $this->assertSame(1600.0, (float) $payment['amount_paid']);
        $this->assertSame([1000.0, 360.0, 240.0], [(float) $payment['principal_applied'], (float) $payment['interest_applied'], (float) $payment['insurance_applied']]);

        $this->assertSame(50.0, (float) $lines[3]['debit']);
        $this->assertSame(30.0, (float) $lines[6]['debit']);
        $this->assertSame(100.0, (float) $lines[7]['debit']);

        $owed = array_sum(self::OPENING);
        $this->assertSame($owed, $this->centavos($statement['summary']['outstanding_balance']));
        $this->assertSame(
            $owed,
            $this->centavos($statement['transaction_totals']['debit']) - $this->centavos($statement['transaction_totals']['credit']),
        );
        $this->assertSame(9100.0, (float) end($lines)['principal_balance']);

        // Total Paid: the past payments, by what they went to.
        $summary = $statement['summary'];
        $this->assertSame(self::HISTORICAL_PAID, $this->centavos($summary['total_paid']));
        $this->assertSame(self::HISTORICAL_PAID, $this->centavos($summary['paid_before_import']));
        $this->assertSame([3000.0, 1080.0, 50.0, 240.0], [(float) $summary['principal_paid'], (float) $summary['interest_paid'], (float) $summary['penalty_paid'], (float) $summary['insurance_paid']]);
        $this->assertSame(
            $this->centavos($summary['total_paid']),
            array_sum(array_map(fn (string $part): int => $this->centavos($summary[$part]), [
                'principal_paid', 'interest_paid', 'penalty_paid', 'insurance_paid', 'build_up_paid', 'overpayment_paid',
            ])),
        );
    }

    public function test_total_paid_holds_the_past_payments_on_every_screen_and_agrees_with_the_parts_paid(): void
    {
        $loan = $this->registeredWithHistory();

        $parts = PaidBeforeLendy::forLoan($loan);
        $table = HistoricalPayment::query()->where('loan_id', $loan->id)->get();
        $this->assertSame([
            'principal' => $table->sum(fn ($p): int => $this->centavos($p->principal_applied)),
            'interest' => $table->sum(fn ($p): int => $this->centavos($p->interest_applied)),
            'penalty' => $table->sum(fn ($p): int => $this->centavos($p->penalty_applied)),
            'insurance' => $table->sum(fn ($p): int => $this->centavos($p->insurance_applied)),
            'build_up' => 0,
            'overpayment' => $table->sum(fn ($p): int => $this->centavos($p->overpayment)),
            'total' => $table->sum(fn ($p): int => $this->centavos($p->amount)),
        ], $parts);
        $this->assertSame(self::HISTORICAL_PAID, $parts['total']);

        $this->travelTo(now()->addDays(3));
        $this->postJson("/api/loans/{$loan->id}/repayments", [
            'payment_date' => now()->toDateString(), 'amount_paid' => 1500, 'method' => 'cash',
        ])->assertCreated();
        $expected = self::HISTORICAL_PAID + 150000;

        $summary = $this->getJson("/api/loans/{$loan->id}/summary")->json('data');
        $this->assertSame($expected, $this->centavos($summary['total_repaid']));
        $this->assertSame(self::HISTORICAL_PAID, $this->centavos($summary['paid_before_import']));
        $this->assertSame(
            $this->centavos($summary['total_repaid']),
            $this->centavos($summary['principal_paid']) + $this->centavos($summary['interest_paid'])
                + $this->centavos($summary['penalty_paid']) + $parts['insurance'],
            'Total Paid is the parts paid on the periods plus the premium.',
        );

        $member = $this->getJson("/api/borrowers/{$loan->borrower_id}/loan-summary")->assertOk()->json('data');
        $this->assertSame($expected, $this->centavos($member['total_paid']));
        $this->assertSame(self::HISTORICAL_PAID, $this->centavos($member['paid_before_import']));
        $this->assertSame(24000, $this->centavos($member['insurance_paid']), 'The premium inside Total Paid, past payments included.');

        $ledger = $this->getJson("/api/reports/subsidiary-ledger/{$loan->borrower_id}")->assertOk()->json('data');
        $this->assertSame($expected, $this->centavos($ledger['loans'][0]['total_paid']));

        // A range counts each past payment on its own date.
        $april = $this->getJson("/api/reports/subsidiary-ledger/{$loan->borrower_id}?date_from=2026-04-01&date_to=2026-04-30")->json('data');
        $this->assertSame(141000, $this->centavos($april['loans'][0]['total_paid']));
        $this->assertSame(141000, $this->centavos($april['loans'][0]['paid_before_import']));
        $december = $this->getJson("/api/reports/subsidiary-ledger/{$loan->borrower_id}?date_from=2026-12-01&date_to=2026-12-31")->json('data');
        $this->assertSame(150000, $this->centavos($december['loans'][0]['total_paid']));
    }

    public function test_the_member_ledger_follows_the_loan_ledger(): void
    {
        $loan = $this->registeredWithHistory();

        $response = $this->getJson("/api/borrowers/{$loan->borrower_id}/ledger")->assertOk();
        $rows = $response->json('data');
        $member = ['closing' => $response->json('meta.closing')];

        $this->assertSame(
            ['release', 'historical_payment', 'historical_penalty', 'historical_payment', 'historical_payment', 'reconciliation_adjustment', 'reconciliation_adjustment'],
            array_column($rows, 'kind'),
        );

        $payment = $rows[1];
        $this->assertSame('2026-02-15', $payment['date']);
        $this->assertSame('OR-1001', $payment['reference']);
        $this->assertSame(1360.0, (float) $payment['credit'], 'The principal, interest and penalty it applied.');
        $this->assertSame(1600.0, (float) $payment['amount_paid']);
        $this->assertSame(240.0, (float) $payment['insurance']);
        $this->assertTrue($payment['historical']);

        $this->assertSame(
            self::OPENING['principal'] + self::OPENING['interest'] + self::OPENING['penalty'],
            $this->centavos($member['closing']['balance']),
        );
        $this->assertSame($member['closing']['balance'], end($rows)['balance']);
    }

    public function test_a_csv_imported_loan_keeps_its_single_paid_before_the_import_line(): void
    {
        $loan = Loan::query()->findOrFail($this->saveEntry()->assertCreated()->json('data.id'));

        $rows = $this->getJson("/api/loans/{$loan->id}/ledger")->assertOk()->json('data.rows');

        $this->assertContains('Paid before the loan was imported', array_column($rows, 'description'));
        $this->assertNotContains('historical_payment', array_column($rows, 'kind'));
    }
}
