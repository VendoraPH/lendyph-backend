<?php

namespace Tests\Feature;

use App\Models\Loan;
use App\Services\LoanAccountNumbers;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * A release's LN- number is taken by value (CRM task LLMP-1 review): past
 * LN-999999 the highest number by text is no longer the highest by value, and
 * another loan taking the same number at the same moment answers 409 in words.
 */
class LoanAccountNumberTest extends TestCase
{
    use SetupLendyPH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_numbering_stays_right_past_ln_999999(): void
    {
        Loan::factory()->create(['loan_account_number' => 'LN-999999']);
        Loan::factory()->create(['loan_account_number' => 'LN-1000000']);

        $this->assertSame('LN-1000001', $this->createReleasedLoan()->fresh()->loan_account_number);
        $this->assertSame('LN-1000002', $this->createReleasedLoan()->fresh()->loan_account_number);
        $this->assertSame(1000002, (int) DB::table('loan_number_sequences')->where('prefix', 'LN')->value('last_number'));
    }

    public function test_the_first_release_numbers_from_one_and_counts_on(): void
    {
        $this->assertSame('LN-000001', $this->createReleasedLoan()->fresh()->loan_account_number);
        $this->assertSame('LN-000002', $this->createReleasedLoan()->fresh()->loan_account_number);
    }

    public function test_a_number_on_file_above_the_series_moves_it_on(): void
    {
        $this->createReleasedLoan();
        Loan::factory()->create(['loan_account_number' => 'LN-000050']);

        $this->assertSame('LN-000051', $this->createReleasedLoan()->fresh()->loan_account_number);
    }

    public function test_a_number_taken_at_the_same_moment_answers_409_in_words(): void
    {
        $other = Loan::factory()->create();

        // Another loan takes the number this release is about to write.
        Loan::updating(function (Loan $updated) use ($other): void {
            if ($updated->id !== $other->id && $updated->isDirty('loan_account_number')) {
                DB::table('loans')->where('id', $other->id)->update(['loan_account_number' => $updated->loan_account_number]);
            }
        });

        try {
            $this->createReleasedLoan();
            $this->fail('The release should have answered 409.');
        } catch (HttpResponseException $conflict) {
            $this->assertSame(409, $conflict->getResponse()->getStatusCode());
            $this->assertSame(
                'Another change to this loan was saved at the same time. Reload and try again.',
                $conflict->getResponse()->getData(true)['message'],
            );
        }

        $this->assertSame(0, Loan::query()->where('loan_account_number', 'LN-000001')->count());
        $this->assertSame(0, (int) DB::table('loan_number_sequences')->where('prefix', 'LN')->value('last_number'));
    }

    public function test_a_number_an_imported_loan_shows_is_never_issued_again(): void
    {
        $this->assertSame('LN-000001', $this->createReleasedLoan()->fresh()->loan_account_number);
        Loan::factory()->create(['external_loan_no' => 'ln-2', 'imported_arrears_baseline' => '2026-01-31']);
        Loan::factory()->create(['external_loan_no' => 'LN-000003', 'imported_arrears_baseline' => '2026-01-31']);

        $this->assertSame('LN-000004', $this->createReleasedLoan()->fresh()->loan_account_number);
        $this->assertSame('LN-000005', $this->createReleasedLoan()->fresh()->loan_account_number);
        $this->assertSame(5, (int) DB::table('loan_number_sequences')->where('prefix', 'LN')->value('last_number'));
    }

    public function test_the_migration_starts_the_ln_series_at_the_highest_value_on_file(): void
    {
        Loan::factory()->create(['loan_account_number' => 'LN-999999']);
        Loan::factory()->create(['loan_account_number' => 'LN-1000000']);
        Loan::factory()->create(['loan_account_number' => 'EXST-99999999']);
        DB::table('loan_number_sequences')->where('prefix', 'LN')->delete();

        $migration = require database_path('migrations/2026_12_12_100100_start_the_ln_loan_number_series.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('loan_number_sequences')->where('prefix', 'LN')->count());
        $this->assertSame(1000000, (int) DB::table('loan_number_sequences')->where('prefix', 'LN')->value('last_number'));
    }

    public function test_parse_reads_ln_numbers_only(): void
    {
        $this->assertSame(1000000, LoanAccountNumbers::parse('ln-1000000'));
        $this->assertNull(LoanAccountNumbers::parse('EXST-00001'));
    }
}
