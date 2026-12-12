<?php

namespace Tests\Feature\CashReferences;

use App\Models\Loan;
use App\Models\Repayment;
use App\Models\Role;
use App\Models\User;
use App\Services\CashReferences;
use App\Services\RepaymentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * CRM task LLMP-4: a cash loan payment gets `PYMT-[year]-[0001]` when it
 * saves.
 *
 * - `[year]` is the payment date's year in Manila, and each year starts again
 *   at 0001 (D2). There is no super admin part (D1): the series is kept under
 *   owner 0.
 * - Assigned on save only, in the payment's own transaction (D3): a preview
 *   or a save that rolls back uses no number.
 * - The server is the source (D5): for cash, a typed reference is replaced;
 *   other methods keep theirs and take no number.
 * - Record Payment, Payment Entry and an extension's "pay" collection in cash
 *   are numbered; auto-pay and the Existing Loans replay are not (D6).
 * - A voided payment keeps its number, and numbers are never reused (D7).
 * - The preview endpoint answers the next number for a date and reserves
 *   nothing (D4). It needs payments:create.
 */
class PaymentCashReferenceTest extends TestCase
{
    use SetupLendyPH;

    private Loan $loan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00', 'Asia/Manila'));
        $this->loan = $this->createReleasedLoan(['start_date' => '2026-12-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_cash_payment_gets_the_next_number_of_its_years_series(): void
    {
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');

        $this->assertSame(['PYMT-2026-0001', 'PYMT-2026-0002'], Repayment::query()->orderBy('id')->pluck('reference_number')->all());
        $this->assertSame(
            [['prefix' => 'PYMT', 'owner_id' => 0, 'year' => 2026, 'last_number' => 2]],
            DB::table('cash_reference_sequences')->get(['prefix', 'owner_id', 'year', 'last_number'])->map(fn ($row) => (array) $row)->all(),
        );
    }

    public function test_a_payment_with_no_method_is_cash_and_is_numbered(): void
    {
        $this->postJson("/api/loans/{$this->loan->id}/repayments", ['payment_date' => '2026-12-13', 'amount_paid' => 500])
            ->assertCreated()
            ->assertJsonPath('data.method', 'cash')
            ->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
    }

    public function test_a_typed_reference_is_replaced_for_cash(): void
    {
        $this->pay(['reference_number' => 'OR-TYPED'])->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');

        $this->assertFalse(Repayment::query()->where('reference_number', 'OR-TYPED')->exists());
    }

    public function test_another_method_keeps_its_reference_and_takes_no_number(): void
    {
        foreach (['gcash' => 'GC-1', 'maya' => 'MY-1', 'bank_transfer' => 'TRF-1', 'online' => 'ONL-1'] as $method => $reference) {
            $this->pay(['method' => $method, 'reference_number' => $reference])->assertCreated()->assertJsonPath('data.reference_number', $reference);
        }

        $this->assertSame(0, DB::table('cash_reference_sequences')->count());
        $this->pay()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
    }

    public function test_the_payment_date_decides_the_year_and_each_year_starts_again_at_0001(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Manila'));

        $this->pay(['payment_date' => '2026-12-31'])->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
        $this->pay(['payment_date' => '2027-01-02'])->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2027-0001');
        $this->pay(['payment_date' => '2027-01-01'])->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2027-0002');
        $this->pay(['payment_date' => '2026-12-31'])->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');
    }

    public function test_the_sequence_is_padded_to_four_digits_and_grows_past_them(): void
    {
        DB::table('cash_reference_sequences')->insert(['prefix' => 'PYMT', 'owner_id' => 0, 'year' => 2026, 'last_number' => 9998]);

        $this->pay()->assertJsonPath('data.reference_number', 'PYMT-2026-9999');
        $this->pay()->assertJsonPath('data.reference_number', 'PYMT-2026-10000');

        $this->assertSame('PYMT-2026-0007', CashReferences::format(CashReferences::PAYMENT, 0, 2026, 7));
        $this->assertSame('PYMT-2027-12345', CashReferences::format(CashReferences::PAYMENT, 0, 2027, 12345));
    }

    public function test_the_series_needs_no_super_admin(): void
    {
        $cashier = $this->userWith(['payments:view', 'payments:create', 'loans:view']);
        User::query()->whereHas('roles', fn ($roles) => $roles->where('name', 'super_admin'))->update(['status' => 'inactive']);
        $this->actingAs($cashier);

        $this->getJson('/api/repayments/cash-reference/next')->assertOk()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
    }

    public function test_the_allocation_preview_uses_no_number(): void
    {
        $this->postJson("/api/loans/{$this->loan->id}/repayments/preview", ['payment_date' => '2026-12-13', 'amount_paid' => 500])->assertOk();

        $this->assertSame(0, DB::table('cash_reference_sequences')->count());
        $this->pay()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
    }

    public function test_a_save_that_fails_after_numbering_gives_its_number_back(): void
    {
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');

        Event::listen('eloquent.created: '.Repayment::class, function (): void {
            throw new RuntimeException('The save fails after the payment row was written.');
        });

        try {
            app(RepaymentService::class)->processRepayment($this->loan->fresh(), 500, '2026-12-13', $this->admin);
            $this->fail('The save was expected to fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('The save fails after the payment row was written.', $e->getMessage());
        }

        Event::forget('eloquent.created: '.Repayment::class);

        $this->assertSame(1, Repayment::query()->count());
        $this->assertSame(1, (int) DB::table('cash_reference_sequences')->where('prefix', 'PYMT')->value('last_number'));
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');
    }

    public function test_a_refused_payment_uses_no_number(): void
    {
        $this->pay(['payment_date' => '2026-11-30'])->assertUnprocessable();
        $this->pay(['amount_paid' => 0])->assertUnprocessable();

        $this->assertSame(0, DB::table('cash_reference_sequences')->count());
        $this->pay()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
    }

    public function test_a_voided_payment_keeps_its_number_and_it_is_never_given_again(): void
    {
        $id = $this->pay()->assertCreated()->json('data.id');

        $this->patchJson("/api/repayments/{$id}/void", ['void_reason' => 'Entered on the wrong loan'])->assertOk();

        $this->assertSame('voided', Repayment::query()->findOrFail($id)->status);
        $this->assertSame('PYMT-2026-0001', Repayment::query()->findOrFail($id)->reference_number);
        $this->pay()->assertCreated()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');
    }

    public function test_an_extension_paid_in_cash_is_numbered_and_one_paid_otherwise_is_not(): void
    {
        $cash = $this->oneMonthLoan();
        $this->postJson("/api/loans/{$cash->id}/extend", ['interest_option' => 'pay', 'reference_number' => 'OR-TYPED'])->assertOk();
        $this->assertSame('PYMT-2026-0001', Repayment::query()->where('loan_id', $cash->id)->sole()->reference_number);

        $gcash = $this->oneMonthLoan();
        $this->postJson("/api/loans/{$gcash->id}/extend", ['interest_option' => 'pay', 'method' => 'gcash', 'reference_number' => 'GC-EXT'])->assertOk();
        $this->assertSame('GC-EXT', Repayment::query()->where('loan_id', $gcash->id)->sole()->reference_number);

        $this->assertSame(1, (int) DB::table('cash_reference_sequences')->where('prefix', 'PYMT')->value('last_number'));
    }

    public function test_the_extension_preview_and_a_deferred_extension_use_no_number(): void
    {
        $loan = $this->oneMonthLoan();

        $this->getJson("/api/loans/{$loan->id}/extension-preview?interest_option=pay")->assertOk();
        $this->postJson("/api/loans/{$loan->id}/extend", ['interest_option' => 'defer'])->assertOk();

        $this->assertSame(0, DB::table('cash_reference_sequences')->count());
    }

    public function test_auto_pay_takes_no_number(): void
    {
        $this->loan->update(['auto_pay' => true, 'cbs_reference' => 'CBS-2026-00001', 'auto_pay_enabled_at' => now(), 'auto_pay_enabled_by' => $this->admin->id]);
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Manila'));
        $due = $this->loan->amortizationSchedules()->orderBy('period_number')->value('due_date');

        $this->postJson('/api/auto-pay/process', ['date_from' => Carbon::parse($due)->toDateString(), 'date_to' => Carbon::parse($due)->toDateString()])
            ->assertCreated()
            ->assertJsonPath('data.processed', 1);

        $repayment = Repayment::query()->where('loan_id', $this->loan->id)->sole();
        $this->assertSame('auto_pay', $repayment->method);
        $this->assertSame('CBS-2026-00001', $repayment->reference_number);
        $this->assertSame(0, DB::table('cash_reference_sequences')->count());
    }

    public function test_the_preview_answers_the_next_number_and_reserves_nothing(): void
    {
        $this->getJson('/api/repayments/cash-reference/next')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['reference_number' => 'PYMT-2026-0001']]);
        $this->getJson('/api/repayments/cash-reference/next')->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
        $this->assertSame(0, DB::table('cash_reference_sequences')->count());

        $this->pay()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
        $this->getJson('/api/repayments/cash-reference/next')->assertJsonPath('data.reference_number', 'PYMT-2026-0002');
    }

    public function test_the_preview_takes_the_date_the_payment_will_carry(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00', 'Asia/Manila'));
        $this->pay(['payment_date' => '2026-12-31'])->assertCreated();

        $this->getJson('/api/repayments/cash-reference/next?date=2026-12-31')->assertOk()->assertJsonPath('data.reference_number', 'PYMT-2026-0002');
        $this->getJson('/api/repayments/cash-reference/next?date=2027-01-02')->assertOk()->assertJsonPath('data.reference_number', 'PYMT-2027-0001');
        $this->getJson('/api/repayments/cash-reference/next')->assertOk()->assertJsonPath('data.reference_number', 'PYMT-2027-0001');

        foreach (['20261231', '2026-12-32', '12/31/2026'] as $written) {
            $this->getJson('/api/repayments/cash-reference/next?date='.urlencode($written))
                ->assertUnprocessable()
                ->assertJsonPath('errors.date.0', 'The payment date must be a date written as year-month-day, such as 2026-11-24.');
        }
    }

    public function test_the_preview_needs_the_permission_to_record_a_payment(): void
    {
        $this->actingAs($this->userWith(['payments:view', 'loans:view']));
        $this->getJson('/api/repayments/cash-reference/next')->assertForbidden();

        $this->actingAs($this->userWith(['loans:view', 'loans:extend']));
        $this->getJson('/api/repayments/cash-reference/next')->assertForbidden();

        $this->actingAs($this->userWith(['payments:create']));
        $this->getJson('/api/repayments/cash-reference/next')->assertOk()->assertJsonPath('data.reference_number', 'PYMT-2026-0001');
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

    /** A one-month upon-maturity loan, which can be extended. */
    private function oneMonthLoan(): Loan
    {
        return $this->createReleasedLoan([
            'product' => ['interest_method' => 'upon_maturity', 'term' => 1, 'frequency' => 'monthly', 'interest_rate' => 3.0],
            'principal_amount' => 60000,
            'start_date' => '2026-12-01',
        ]);
    }

    /** @param  list<string>  $permissions */
    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'pymt_probe_'.Str::lower(Str::random(8)), 'guard_name' => 'web']);
        $role->givePermissionTo($permissions);
        $user = User::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);
        $user->branches()->sync([$this->branch->id]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }
}
