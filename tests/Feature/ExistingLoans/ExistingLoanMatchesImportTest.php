<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\Borrower;
use App\Models\CsvImportRun;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Services\CsvImport\CsvImportProcessor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsCsvImports;

/**
 * Contract test 1: one engine. A loan saved by the Add Existing Loan form is
 * the same record a one-row Data Import loans file makes for the same figures:
 * every `loans` column that matters, and every schedule row.
 */
class ExistingLoanMatchesImportTest extends TestCase
{
    use BuildsCsvImports;

    /**
     * The columns that tell two loans apart by identity, never by figures. The
     * form's loan also gets its EXST- number (CRM task LLMP-1); the file's
     * keeps none.
     */
    private const IDENTITY_COLUMNS = ['id', 'application_number', 'loan_account_number', 'external_loan_no', 'created_at', 'updated_at'];

    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-07-10 09:00'));
        $this->seedForImport();

        $this->product = LoanProduct::factory()->create([
            'name' => 'Salary Loan',
            'interest_rate' => 3.0,
            'interest_method' => 'straight',
            'term' => 6,
            'frequency' => 'monthly',
            'penalty_rate' => 2.0,
            'grace_period_days' => 3,
            'min_amount' => 1000,
            'max_amount' => 1000000,
        ]);
    }

    /**
     * Import one member and one loan, as the Data Import does, and return the loan.
     *
     * @param  array<string, string>  $loanCells
     */
    private function importLoan(array $loanCells): Loan
    {
        $run = $this->makeRun(['product_mapping' => ['Salary Loan' => $this->product->id]]);
        $this->makeFile($run, 'customers', [$this->customerRow('A-001')]);
        $this->makeFile($run, 'loans', [$this->loanRow('A-001', 'L-0001', $loanCells)]);

        $processor = new CsvImportProcessor;

        for ($tick = 0; $tick < 50; $tick++) {
            if ($processor->advance($run)->idle) {
                break;
            }

            $run->refresh();
        }

        $this->assertSame('completed', $run->refresh()->phase);

        return Loan::query()->where('external_loan_no', 'L-0001')->sole();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function enterLoan(array $body): Loan
    {
        $this->actingAs($this->admin);

        // The same member, release date and amount as the imported loan: the
        // likely-duplicate check asks, and this comparison saves anyway.
        $response = $this->postJson('/api/existing-loans', [...$body, 'confirm_duplicate' => true])->assertCreated();

        return Loan::query()->findOrFail($response->json('data.id'));
    }

    /**
     * @return array<string, mixed>
     */
    private function loanColumns(Loan $loan): array
    {
        $row = (array) DB::table('loans')->where('id', $loan->id)->first();

        return array_diff_key($row, array_flip(self::IDENTITY_COLUMNS));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function scheduleRows(Loan $loan): array
    {
        return DB::table('amortization_schedules')->where('loan_id', $loan->id)->orderBy('period_number')->get()
            ->map(fn (object $row): array => array_diff_key((array) $row, array_flip(['id', 'loan_id', 'created_at', 'updated_at'])))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sameFiguresAsTheRow(Borrower $member, array $overrides = []): array
    {
        return array_merge([
            'borrower_id' => $member->id,
            'loan_product_id' => $this->product->id,
            'external_loan_no' => 'L-0002',
            'purpose' => 'Additional capital',
            'principal_amount' => '60000.00',
            'interest_rate' => '3.0',
            'payment_frequency' => 'monthly',
            'term_in_months' => 6,
            'date_released' => '2026-01-15',
            'maturity_date' => '2026-07-15',
            'interest_amount' => '10800.00',
            'processing_fee' => '1200.00',
            'service_fee' => '600.00',
            'as_of_date' => '2026-06-30',
            'principal_balance' => '40000.00',
            'interest_balance' => '7200.00',
        ], $overrides);
    }

    public function test_the_form_saves_the_loan_a_one_row_import_makes(): void
    {
        $imported = $this->importLoan([]);
        $member = Borrower::query()->findOrFail($imported->borrower_id);

        $entered = $this->enterLoan($this->sameFiguresAsTheRow($member));

        $this->assertSame($this->loanColumns($imported), $this->loanColumns($entered));
        $this->assertCount(6, $this->scheduleRows($entered));
        $this->assertSame($this->scheduleRows($imported), $this->scheduleRows($entered));
        $this->assertSame('L-0002', $entered->external_loan_no);
        $this->assertNull($imported->loan_account_number);
        $this->assertSame('EXST-00001', $entered->loan_account_number);
    }

    public function test_the_filled_in_maturity_date_and_interest_make_the_same_loan(): void
    {
        $imported = $this->importLoan([]);
        $member = Borrower::query()->findOrFail($imported->borrower_id);

        // Six months at 3% a month on ₱60,000.00 ends on Jul 15, 2026 and
        // charges ₱10,800.00: the figures the file states.
        $entered = $this->enterLoan($this->sameFiguresAsTheRow($member, ['maturity_date' => null, 'interest_amount' => null]));

        $this->assertSame($this->loanColumns($imported), $this->loanColumns($entered));
        $this->assertSame($this->scheduleRows($imported), $this->scheduleRows($entered));
    }

    public function test_a_weekly_loan_with_another_fee_matches_too(): void
    {
        $cells = [
            'loan_amount' => '20,000.00',
            'loan_balance' => '7,500.00',
            'interest_rate' => '0.75',
            'interest_amount' => '3,900.00',
            'interest_balance' => '1,200.00',
            'term_in_months' => '6',
            'payment_frequency' => 'Weekly',
            'interest_type' => 'Straight',
            'date_released' => '2026-01-05',
            'maturity_date' => '2026-07-06',
            'processing_fee' => '',
            'service_fee' => '',
            'other_fee_detail' => 'Notarial',
            'other_fee_amount' => '150.00',
        ];

        $imported = $this->importLoan($cells);
        $member = Borrower::query()->findOrFail($imported->borrower_id);

        $entered = $this->enterLoan($this->sameFiguresAsTheRow($member, [
            'principal_amount' => '20000.00',
            'interest_rate' => '0.75',
            'payment_frequency' => 'weekly',
            'term_in_months' => 6,
            'date_released' => '2026-01-05',
            'maturity_date' => '2026-07-06',
            'interest_amount' => '3900.00',
            'processing_fee' => null,
            'service_fee' => null,
            'other_fee_detail' => 'Notarial',
            'other_fee_amount' => '150.00',
            'principal_balance' => '7500.00',
            'interest_balance' => '1200.00',
        ]));

        $this->assertSame($this->loanColumns($imported), $this->loanColumns($entered));
        $this->assertSame($this->scheduleRows($imported), $this->scheduleRows($entered));
        $this->assertSame('weekly', DB::table('loans')->where('id', $entered->id)->value('interest_rate_frequency'));
    }

    public function test_the_csv_import_still_writes_the_loan_it_always_did(): void
    {
        $imported = $this->importLoan([]);

        $this->assertSame('ongoing', $imported->status);
        $this->assertSame('2026-06-30', $imported->imported_arrears_baseline->toDateString());
        $this->assertNull($imported->loan_account_number);
        $this->assertNull($imported->released_by);
        $this->assertSame('2026-01-15', $imported->released_at->toDateString());
        $this->assertSame('60000.00', (string) $imported->principal_amount);
        $this->assertSame('1800.00', (string) $imported->total_deductions);
        $this->assertSame('58200.00', (string) $imported->net_proceeds);
        $this->assertEquals(
            [['name' => 'Processing Fee', 'amount' => '1200.00', 'type' => 'fixed', 'original_value' => '1200.00'],
                ['name' => 'Service Fee', 'amount' => '600.00', 'type' => 'fixed', 'original_value' => '600.00']],
            $imported->deductions,
        );
        $this->assertSame(Loan::SCHEDULE_ROUNDING_EXACT, $imported->schedule_rounding);
        $this->assertSame(CsvImportRun::query()->value('initiated_by'), $imported->created_by);
    }
}
