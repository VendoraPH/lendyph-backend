<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\Borrower;
use App\Models\Branch;
use App\Models\Loan;
use App\Services\ExistingLoans\ExistingLoanEntry;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * EXST- numbers on two real connections (CRM task LLMP-1, D3): two
 * registrations at the same moment, in different branches (one branch's
 * saves already queue on its lock), never take the same number, and one that
 * waits too long for the series answers 409 with nothing saved and no number
 * used.
 */
class ExistingLoanNumberRaceTest extends TestCase
{
    use BuildsExistingLoans;

    /** The other connection can only see rows this one has committed. */
    protected bool $wrapsEachTestInTransaction = false;

    private const OTHER_CONNECTION = 'existing_loan_number_race';

    /** ExistingLoanNumbers::assign()'s first lock: the newest loan, as Loan::booted() takes it (review L1). */
    private const NEWEST_LOAN_LOCK = 'from `loans` order by `id` desc limit 1 for update';

    /** A member in another branch: saves in one branch queue on its lock (BranchWriteGuard) before the series. */
    private Borrower $elsewhere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();
        $this->elsewhere = Borrower::factory()->create(['branch_id' => Branch::factory()->create()->id, 'status' => 'active']);

        config(['database.connections.'.self::OTHER_CONNECTION => config('database.connections.'.DB::getDefaultConnection())]);
        DB::purge(self::OTHER_CONNECTION);
        DB::connection(self::OTHER_CONNECTION)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        DB::connection(self::OTHER_CONNECTION)->rollBack(0);
        DB::purge(self::OTHER_CONNECTION);

        parent::tearDown();
    }

    public function test_a_save_waits_for_a_registration_holding_the_series_and_never_takes_its_number(): void
    {
        $this->saveEntry()->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00001');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $other = DB::connection(self::OTHER_CONNECTION);
        $other->beginTransaction();
        $other->table('loan_number_sequences')->where('prefix', 'EXST')->lockForUpdate()->first();

        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002'])->assertStatus(409)->assertExactJson(['message' => ExistingLoanEntry::BUSY]);
        $this->assertFalse(Loan::query()->where('external_loan_no', 'MCC-0002')->exists());

        $other->rollBack();
        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00002');
    }

    public function test_a_save_beaten_to_the_series_takes_the_number_after_the_one_committed(): void
    {
        $this->saveEntry()->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00001');
        $interleaved = false;

        // Right before this save locks the newest loan, then the series, another registration
        // commits the next number on the other connection, through the same code.
        DB::connection()->beforeExecuting(function (string $query) use (&$interleaved): void {
            if ($interleaved || ! str_contains($query, self::NEWEST_LOAN_LOCK)) {
                return;
            }

            $interleaved = true;
            $this->onTheOtherConnection(fn () => app(ExistingLoanEntry::class)->store($this->entry(['external_loan_no' => 'OTHER-1', 'borrower_id' => $this->elsewhere->id]), $this->admin));
        });

        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00003');

        $this->assertTrue($interleaved);
        $this->assertSame('EXST-00002', Loan::query()->where('external_loan_no', 'OTHER-1')->value('loan_account_number'));
        $this->assertSame(3, Loan::query()->where('loan_account_number', 'like', 'EXST-%')->distinct()->count('loan_account_number'));
    }

    public function test_two_first_registrations_never_both_start_the_series(): void
    {
        $interleaved = false;

        // The series row doesn't exist yet: another first registration
        // starts it and commits while this one is about to.
        DB::connection()->beforeExecuting(function (string $query) use (&$interleaved): void {
            if ($interleaved || ! str_contains($query, self::NEWEST_LOAN_LOCK)) {
                return;
            }

            $interleaved = true;
            $this->onTheOtherConnection(fn () => app(ExistingLoanEntry::class)->store($this->entry(['external_loan_no' => 'OTHER-1', 'borrower_id' => $this->elsewhere->id]), $this->admin));
        });

        $this->saveEntry()->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00002');

        $this->assertTrue($interleaved);
        $this->assertSame('EXST-00001', Loan::query()->where('external_loan_no', 'OTHER-1')->value('loan_account_number'));
        $this->assertSame(1, DB::table('loan_number_sequences')->where('prefix', 'EXST')->count());
        $this->assertSame(2, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));
    }

    /** Run `$save` as another request would, on the other connection, committed. */
    private function onTheOtherConnection(Closure $save): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::OTHER_CONNECTION);

        try {
            $save();
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
