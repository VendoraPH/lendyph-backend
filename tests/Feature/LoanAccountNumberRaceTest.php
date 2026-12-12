<?php

namespace Tests\Feature;

use App\Models\Borrower;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Services\LoanService;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * LN- numbers on two real connections (CRM task LLMP-1 review, L5): two
 * releases at the same moment never take the same number, and one that waits
 * too long for the LN- series answers 409 with nothing released and no number
 * used.
 */
class LoanAccountNumberRaceTest extends TestCase
{
    use SetupLendyPH;

    /** The other connection can only see rows this one has committed. */
    protected bool $wrapsEachTestInTransaction = false;

    private const OTHER_CONNECTION = 'loan_account_number_race';

    /** release()'s first numbering lock: the highest LN- row by text. */
    private const HIGHEST_LN_LOCK = 'order by `loan_account_number` desc limit 1 for update';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();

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

    public function test_a_release_waits_for_one_holding_the_ln_series_and_never_takes_its_number(): void
    {
        $this->assertSame('LN-000001', $this->createReleasedLoan()->fresh()->loan_account_number);
        $loan = $this->approvedLoan();

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $other = DB::connection(self::OTHER_CONNECTION);
        $other->beginTransaction();
        $other->table('loan_number_sequences')->where('prefix', 'LN')->lockForUpdate()->first();

        try {
            app(LoanService::class)->release($loan, $this->admin);
            $this->fail('The release should have answered 409.');
        } catch (HttpResponseException $conflict) {
            $this->assertSame(409, $conflict->getResponse()->getStatusCode());
        }

        $this->assertSame('approved', $loan->fresh()->status);
        $this->assertNull($loan->fresh()->loan_account_number);

        $other->rollBack();
        $this->assertSame('LN-000002', app(LoanService::class)->release($loan->fresh(), $this->admin)->fresh()->loan_account_number);
    }

    public function test_a_release_beaten_to_the_series_takes_the_number_after_the_one_committed(): void
    {
        $this->assertSame('LN-000001', $this->createReleasedLoan()->fresh()->loan_account_number);
        $mine = $this->approvedLoan();
        $theirs = $this->approvedLoan();
        $interleaved = false;

        // Right before this release locks the highest LN- row, another release
        // commits the next number on the other connection, through the same code.
        DB::connection()->beforeExecuting(function (string $query) use (&$interleaved, $theirs): void {
            if ($interleaved || ! str_contains($query, self::HIGHEST_LN_LOCK)) {
                return;
            }

            $interleaved = true;
            $this->onTheOtherConnection(fn () => app(LoanService::class)->release(Loan::query()->findOrFail($theirs->id), $this->admin));
        });

        $released = app(LoanService::class)->release($mine, $this->admin);

        $this->assertTrue($interleaved);
        $this->assertSame('LN-000002', $theirs->fresh()->loan_account_number);
        $this->assertSame('LN-000003', $released->fresh()->loan_account_number);
        $this->assertSame(3, (int) DB::table('loan_number_sequences')->where('prefix', 'LN')->value('last_number'));
    }

    /** A loan approved and ready to release, as createReleasedLoan() makes it, without the release. */
    private function approvedLoan(): Loan
    {
        $product = LoanProduct::factory()->create([
            'interest_rate' => 3.0,
            'interest_method' => 'straight',
            'term' => 6,
            'frequency' => 'monthly',
            'penalty_rate' => 2.0,
            'grace_period_days' => 3,
        ]);
        $borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $service = app(LoanService::class);

        $loan = $service->createLoan([
            'borrower_id' => $borrower->id,
            'loan_product_id' => $product->id,
            'principal_amount' => 60000,
            'start_date' => now()->toDateString(),
        ], $this->admin);

        $service->submitForReview($loan);
        $service->approve($loan, $this->admin, 'Approved for testing');

        return $loan->fresh();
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
