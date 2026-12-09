<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\Loan;
use App\Models\ShareCapitalLedger;
use App\Services\Linda\LindaAnswerer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLookupRequest;
use App\Services\Portal\Pdf\PortalPdf;
use App\Services\Portal\Pdf\PortalStatements;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * Plan §6.1: on a Share Capital Build-Up loan, a past payment's excess is
 * its recorded build-up (credited to nothing, posting nothing), never an
 * overpayment, and no longer awaited; a registered loan's past payments read
 * "before Lendy", never "before the import".
 */
class RegisteredLoanBuildUpAndWordingTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_a_past_payments_build_up_reads_as_recorded_build_up_never_an_overpayment(): void
    {
        $loan = $this->registered();
        $this->getJson("/api/loans/{$loan->id}/ledger")->assertOk();

        // A build-up loan whose ten past payments each carried ₱100.00 of
        // build-up beyond the period they paid.
        DB::table('loans')->where('id', $loan->id)->update(['scb_amount' => 100]);
        DB::table('historical_payments')->where('loan_id', $loan->id)->update(['amount' => 1460, 'overpayment' => 100]);

        $ledger = $this->getJson("/api/loans/{$loan->id}/ledger")->assertOk()->json('data');
        $payments = collect($ledger['rows'])->where('kind', 'historical_payment')->values();
        $this->assertCount(10, $payments);
        foreach ($payments as $row) {
            $this->assertSame(10000, $this->centavos($row['scb']));
            $this->assertSame(0, $this->centavos($row['overpayment']));
        }
        $release = $this->centavos($ledger['rows'][0]['scb']);
        $this->assertGreaterThan(100000, $release);
        $this->assertSame(max(0, $release - 100000), $this->centavos($ledger['closing']['scb']), 'The build-up already paid is no longer awaited.');

        $statement = $this->getJson("/api/reports/statement-of-account/{$loan->id}")->assertOk()->json('data');
        foreach (collect($statement['transactions'])->where('type', 'historical_payment') as $line) {
            $this->assertSame(100.0, (float) $line['build_up_applied']);
            $this->assertSame(0.0, (float) $line['overpayment_applied']);
        }
        $this->assertSame(1000.0, (float) $statement['summary']['build_up_paid']);
        $this->assertSame(0.0, (float) $statement['summary']['overpayment_paid']);

        $history = $this->getJson("/api/loans/{$loan->id}/repayments")->assertOk()->json('historical_payments');
        $this->assertSame(['100.00', '0.00'], [$history[0]['build_up'], $history[0]['overpayment']]);

        // Credited to nothing, posted nowhere.
        $this->assertSame(0, ShareCapitalLedger::query()->where('borrower_id', $loan->borrower_id)->count());
        $this->assertSame(0, DB::table('accounting_journals')->count());
    }

    public function test_a_non_members_build_up_loan_reads_its_past_excess_as_the_engine_would(): void
    {
        $loan = $this->registered();
        DB::table('loans')->where('id', $loan->id)->update(['scb_amount' => 100]);
        DB::table('borrowers')->where('id', $loan->borrower_id)->update(['status' => 'pending']);
        DB::table('historical_payments')->where('loan_id', $loan->id)->update(['amount' => 1460, 'overpayment' => 100]);

        $history = $this->getJson("/api/loans/{$loan->id}/repayments")->assertOk()->json('historical_payments');
        $this->assertSame(['0.00', '100.00'], [$history[0]['build_up'], $history[0]['overpayment']]);

        $statement = $this->getJson("/api/reports/statement-of-account/{$loan->id}")->assertOk()->json('data');
        $this->assertSame(0.0, (float) $statement['summary']['build_up_paid']);
        $this->assertSame(1000.0, (float) $statement['summary']['overpayment_paid']);
    }

    public function test_an_ordinary_loans_past_excess_stays_an_overpayment(): void
    {
        $loan = $this->registered();
        DB::table('historical_payments')->where('loan_id', $loan->id)->where('sequence', 10)->update(['amount' => 1400, 'overpayment' => 40]);

        $history = $this->getJson("/api/loans/{$loan->id}/repayments")->assertOk()->json('historical_payments');
        $this->assertSame(['0.00', '40.00'], [$history[9]['build_up'], $history[9]['overpayment']]);
    }

    public function test_the_portal_statement_and_linda_say_paid_before_lendy(): void
    {
        $loan = $this->registered();

        $html = app(PortalPdf::class)->html(app(PortalStatements::class)->loan($loan->fresh()));
        $this->assertStringContainsString('Paid before Lendy', $html);
        $this->assertStringNotContainsString('imported', $html);

        $reply = app(LindaAnswerer::class)->lookup(
            $this->admin,
            new LindaLookupRequest(LindaLookupRequest::LOAN, LindaIntent::LoanDetails, $loan->application_number),
        );

        $this->assertSame('answered', $reply->outcome);
        $this->assertStringContainsString('No payment has been recorded in Lendy yet; ₱13,600.00 was paid before Lendy.', $reply->answer);
        $this->assertStringNotContainsString('import', $reply->answer);
    }

    public function test_an_imported_loan_keeps_its_wording(): void
    {
        $loan = Loan::query()->findOrFail($this->saveEntry()->assertCreated()->json('data.id'));

        $reply = app(LindaAnswerer::class)->lookup(
            $this->admin,
            new LindaLookupRequest(LindaLookupRequest::LOAN, LindaIntent::LoanDetails, $loan->application_number),
        );

        $this->assertStringContainsString('since the import', $reply->answer);
    }
}
