<?php

namespace Tests\Feature;

use App\Models\Borrower;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\SavingsIdempotencyKey;
use App\Services\GeneratedNumberWrite;
use Closure;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use ReflectionProperty;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * POST /loans with an Idempotency-Key under a concurrency failure (ClickUp
 * 14zfbg0fydb, the money review of #444). The key and the loan are written in
 * one transaction run by GeneratedNumberWrite::run(), which tries it again in
 * a fresh transaction up to GeneratedNumberWrite::MAX_TRIES times, then
 * answers 409. Nothing is left behind by a try that failed: exactly one loan
 * and one key once a try succeeds, none when every try failed.
 *
 * A lock wait timeout is tried again as a deadlock is. IdempotentWrite nests
 * its own transaction inside the runner's, and Laravel hands the runner a
 * deadlock exception without the driver's error code, so the runner can't
 * tell a lock wait timeout apart. On MySQL each try waits out the server's
 * lock wait first. Without a key, the create's own transaction answers 409 at
 * once, a deadlock and a lock wait timeout alike.
 */
class LoanCreateIdempotencyRetryTest extends TestCase
{
    use SetupLendyPH;

    /**
     * Opted out of the per-test transaction, as GeneratedNumberCollisionTest
     * is: inside one, the runner's transaction would be a savepoint, and it
     * leaves the retry to the outermost transaction.
     */
    protected bool $wrapsEachTestInTransaction = false;

    private const DEADLOCK = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

    private const LOCK_WAIT_TIMEOUT = ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'];

    private Borrower $borrower;

    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $this->product = LoanProduct::factory()->create();
    }

    public function test_a_deadlock_is_tried_again_and_leaves_one_loan_and_one_key(): void
    {
        $key = (string) Str::uuid();
        $fired = $this->failOnInsertInto('loans', self::DEADLOCK, times: 2);

        $this->postJson('/api/loans', $this->payload(), ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');

        $this->assertSame(2, $fired());
        $this->assertSame(1, $this->loans());
        $this->assertSame(1, SavingsIdempotencyKey::query()->where('key', $key)->count());
    }

    public function test_a_deadlock_on_every_try_answers_409_after_five_and_leaves_nothing(): void
    {
        $key = (string) Str::uuid();
        $fired = $this->failOnInsertInto('loans', self::DEADLOCK, times: PHP_INT_MAX);

        $this->postJson('/api/loans', $this->payload(), ['Idempotency-Key' => $key])
            ->assertConflict()
            ->assertExactJson(['message' => GeneratedNumberWrite::LOAN_APPLICATION_CONFLICT]);

        $this->assertSame(GeneratedNumberWrite::MAX_TRIES, $fired());
        $this->assertSame(0, $this->loans());
        $this->assertSame(0, SavingsIdempotencyKey::query()->where('key', $key)->count());
    }

    /** As it is: tried again like a deadlock, then 409, with nothing left. */
    public function test_a_lock_wait_timeout_with_a_key_is_tried_again_like_a_deadlock_then_answers_409(): void
    {
        $key = (string) Str::uuid();
        $fired = $this->failOnInsertInto('loans', self::LOCK_WAIT_TIMEOUT, times: PHP_INT_MAX);

        $this->postJson('/api/loans', $this->payload(), ['Idempotency-Key' => $key])
            ->assertConflict()
            ->assertExactJson(['message' => GeneratedNumberWrite::LOAN_APPLICATION_CONFLICT]);

        $this->assertSame(GeneratedNumberWrite::MAX_TRIES, $fired());
        $this->assertSame(0, $this->loans());
        $this->assertSame(0, SavingsIdempotencyKey::query()->where('key', $key)->count());
    }

    public function test_without_a_key_a_lock_wait_timeout_answers_409_at_once(): void
    {
        $fired = $this->failOnInsertInto('loans', self::LOCK_WAIT_TIMEOUT, times: PHP_INT_MAX);

        $this->postJson('/api/loans', $this->payload())
            ->assertConflict()
            ->assertExactJson(['message' => GeneratedNumberWrite::LOAN_APPLICATION_CONFLICT]);

        $this->assertSame(1, $fired());
        $this->assertSame(0, $this->loans());
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'borrower_id' => $this->borrower->id,
            'loan_product_id' => $this->product->id,
            'principal_amount' => 10000,
            'start_date' => now()->toDateString(),
        ];
    }

    private function loans(): int
    {
        return Loan::query()->where('borrower_id', $this->borrower->id)->count();
    }

    /**
     * Refuse the first `$times` INSERTs into `$table` with the driver error
     * MySQL raises for `$errorInfo`, built the way PDO builds it
     * (GeneratedNumberCollisionTest's helper).
     *
     * @param  array{0: string, 1: int, 2: string}  $errorInfo
     * @return Closure(): int how many fired
     */
    private function failOnInsertInto(string $table, array $errorInfo, int $times): Closure
    {
        $fired = 0;

        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$fired, $table, $errorInfo, $times): void {
            if ($fired >= $times || ! str_starts_with($query, "insert into `{$table}`")) {
                return;
            }

            $fired++;

            [$sqlState, $driverCode, $driverMessage] = $errorInfo;
            $pdo = new PDOException("SQLSTATE[{$sqlState}]: General error: {$driverCode} {$driverMessage}");
            $pdo->errorInfo = $errorInfo;
            (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $sqlState);

            throw new QueryException(DB::connection()->getName(), $query, $bindings, $pdo);
        });

        return function () use (&$fired): int {
            return $fired;
        };
    }
}
