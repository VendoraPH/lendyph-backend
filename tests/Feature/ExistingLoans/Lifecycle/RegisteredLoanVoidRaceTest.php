<?php

namespace Tests\Feature\ExistingLoans\Lifecycle;

use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\ExistingLoanRegistration;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Voiding a registered existing loan while a payment holds its row, on two
 * real connections: 409 with nothing written, never a void under a payment
 * nor a 500 on the lock wait.
 */
class RegisteredLoanVoidRaceTest extends TestCase
{
    use BuildsRegistrations;

    /** The other connection only sees rows this one has committed. */
    protected bool $wrapsEachTestInTransaction = false;

    private const OTHER_CONNECTION = 'registered_void_race';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();

        config(['database.connections.'.self::OTHER_CONNECTION => config('database.connections.'.DB::getDefaultConnection())]);
        DB::purge(self::OTHER_CONNECTION);
        DB::connection(self::OTHER_CONNECTION)->statement('SET SESSION innodb_lock_wait_timeout = 1');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        DB::purge(self::OTHER_CONNECTION);
        DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');

        parent::tearDown();
    }

    public function test_a_void_waiting_on_a_payment_holding_the_loan_row_answers_409_and_writes_nothing(): void
    {
        $loan = $this->registered();
        $events = BillableEvent::query()->count();

        // A payment in flight holds the loan's row (RepaymentService locks it first).
        $other = DB::connection(self::OTHER_CONNECTION);
        $other->beginTransaction();
        $other->table('loans')->where('id', $loan->id)->lockForUpdate()->first();

        try {
            $this->patchJson("/api/loans/{$loan->id}/void")
                ->assertStatus(409)
                ->assertExactJson(['message' => 'Another change to this loan was saved at the same time. Reload and try again.']);
        } finally {
            $other->rollBack();
        }

        $this->assertSame('ongoing', $loan->fresh()->status);
        $this->assertSame('registered', ExistingLoanRegistration::query()->findOrFail($loan->registration_id)->status);
        $this->assertSame($events, BillableEvent::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'existing_loan_voided')->count());

        // Once the payment's lock is gone, the void goes through.
        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();
    }
}
