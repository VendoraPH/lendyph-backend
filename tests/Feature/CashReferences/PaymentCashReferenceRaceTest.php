<?php

namespace Tests\Feature\CashReferences;

use App\Models\Loan;
use App\Models\Repayment;
use App\Services\RepaymentService;
use Closure;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PDOException;
use ReflectionProperty;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Cash payment numbers (CRM task LLMP-4) on two real connections: no two
 * payments ever take the same `PYMT-` number.
 *
 * - A payment locks its loan, then (for cash) the PYMT series row FOR UPDATE,
 *   then the newest repayment for its receipt number.
 * - A payment that waits too long for another save holding the series
 *   answers 409 with nothing saved and no number used.
 * - A payment another one beats to the series reads the number that one
 *   committed, and takes the next.
 * - Two first payments of a year that start the series at once: the loser's
 *   deadlock answers 409 with nothing saved. A loan's money write is never
 *   run twice in one request (LoanWriteTransaction), so it is not retried.
 */
class PaymentCashReferenceRaceTest extends TestCase
{
    use SetupLendyPH;

    /** The other connection can only see rows this one has committed. */
    protected bool $wrapsEachTestInTransaction = false;

    private const OTHER_CONNECTION = 'payment_cash_reference_race';

    private const CONFLICT = 'Another change to this loan was saved at the same time. Reload and try again.';

    private Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00', 'Asia/Manila'));
        $this->loan = $this->createReleasedLoan(['start_date' => '2026-12-01']);

        config(['database.connections.'.self::OTHER_CONNECTION => config('database.connections.'.DB::getDefaultConnection())]);
        DB::purge(self::OTHER_CONNECTION);
        DB::connection(self::OTHER_CONNECTION)->statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        DB::connection(self::OTHER_CONNECTION)->rollBack(0);
        DB::purge(self::OTHER_CONNECTION);
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_cash_payment_locks_its_series_after_its_loan_and_before_its_receipt(): void
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            if ($query->connection->transactionLevel() > 0 && str_contains($query->sql, 'for update')) {
                $statements[] = $query->sql;
            }
        });

        $this->pay()->assertCreated();

        $loan = $this->firstIndex($statements, 'from `loans`');
        $series = $this->firstIndex($statements, 'from `cash_reference_sequences`');
        $receipt = $this->firstIndex($statements, 'from `repayments`');

        $this->assertTrue($loan < $series && $series < $receipt, implode("\n", $statements));
    }

    public function test_a_cash_payment_waits_for_a_save_holding_its_series_and_never_takes_its_number(): void
    {
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $other = DB::connection(self::OTHER_CONNECTION);
        $other->beginTransaction();
        $other->table('cash_reference_sequences')->where('prefix', 'PYMT')->lockForUpdate()->first();

        $this->pay()->assertStatus(409)->assertExactJson(['message' => self::CONFLICT]);
        $this->assertSame(1, Repayment::query()->count());

        $other->rollBack();
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');
    }

    public function test_a_payment_beaten_to_its_series_takes_the_number_after_the_one_committed(): void
    {
        $neighbour = $this->createReleasedLoan(['start_date' => '2026-12-01']);
        $interleaved = false;

        // Right before this payment locks its series, another payment on
        // another loan commits the first number on the other connection.
        DB::connection()->beforeExecuting(function (string $query) use (&$interleaved, $neighbour): void {
            if ($interleaved || ! str_contains($query, 'from `cash_reference_sequences`') || ! str_contains($query, 'for update')) {
                return;
            }

            $interleaved = true;
            $this->onTheOtherConnection(fn () => app(RepaymentService::class)->processRepayment(Loan::query()->findOrFail($neighbour->id), 300, '2026-12-13', $this->admin));
        });

        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');

        $this->assertTrue($interleaved);
        $this->assertSame('PYMT-2026-0001', Repayment::query()->where('loan_id', $neighbour->id)->value('reference_number'));
        $this->assertSame(2, Repayment::query()->distinct()->count('reference_number'));
    }

    public function test_a_deadlock_starting_a_series_answers_409_with_nothing_saved_and_no_number_used(): void
    {
        $this->deadlockOnce('insert into `cash_reference_sequences`');

        $this->pay()->assertStatus(409)->assertExactJson(['message' => self::CONFLICT]);
        $this->assertSame(0, Repayment::query()->count());
        $this->assertSame(0, DB::table('cash_reference_sequences')->count());

        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
    }

    private function pay(array $overrides = []): TestResponse
    {
        return $this->postJson("/api/loans/{$this->loan->id}/repayments", [
            'payment_date' => '2026-12-13',
            'amount_paid' => 500,
            'method' => 'cash',
            ...$overrides,
        ]);
    }

    /** @param  list<string>  $statements */
    private function firstIndex(array $statements, string $needle): int
    {
        foreach ($statements as $i => $sql) {
            if (str_contains($sql, $needle)) {
                return $i;
            }
        }

        $this->fail("No locking read {$needle}:\n".implode("\n", $statements));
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

    private function deadlockOnce(string $statementStart): void
    {
        $fired = false;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$fired, $statementStart): void {
            if ($fired || ! str_starts_with($query, $statementStart)) {
                return;
            }

            $fired = true;
            $errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
            $pdo = new PDOException("SQLSTATE[{$errorInfo[0]}]: General error: {$errorInfo[1]} {$errorInfo[2]}");
            $pdo->errorInfo = $errorInfo;
            (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $errorInfo[0]);

            throw new QueryException(DB::connection()->getName(), $query, $bindings, $pdo);
        });
    }
}
