<?php

namespace Tests\Feature\Accounting\Expenses;

use App\Models\AccountingExpense;
use App\Models\AccountingExpenseCategory;
use Database\Factories\AccountingExpenseFactory;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Tests\Traits\PostsJournals;
use Tests\Traits\SetupLendyPH;

/**
 * What an expense's `state` and `voided_at` do to every figure read from
 * expense records: a draft is in none, one the opening balances already hold
 * counts and is owed like any other, and a voided one is in none. Linda's
 * answer and the branch closure checklist have their own cases beside theirs.
 */
class ExpenseStatesTest extends TestCase
{
    use PostsJournals, SetupLendyPH;

    private const NOTHING = ['count' => 0, 'amount' => 0, 'amount_paid' => 0, 'amount_due' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->seedChartOfAccounts();
    }

    public function test_a_draft_counts_in_no_total_and_no_status(): void
    {
        $this->everySettlement(fn () => AccountingExpense::factory()->draft());

        $meta = $this->getJson('/api/accounting/expenses')->assertOk()->json('meta');
        $this->assertSame(self::NOTHING, $meta['totals']);
        $this->assertSame(['unpaid' => 0, 'partially_paid' => 0, 'paid' => 0, 'overdue' => 0, 'reversed' => 0], $meta['stats']);

        foreach (AccountingExpense::STATUSES as $status) {
            $this->getJson("/api/accounting/expenses?status={$status}")->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_a_draft_reads_draft_and_owes_nothing(): void
    {
        $this->everySettlement(fn () => AccountingExpense::factory()->draft());

        foreach (AccountingExpense::query()->get() as $draft) {
            $this->assertTrue($draft->isDraft());
            $this->assertFalse($draft->isReversed());
            $this->assertSame(['draft', 0], [$draft->status(), $draft->amountDue()]);
        }

        $this->assertSame(5, AccountingExpense::query()->withStatus('draft')->count());
    }

    public function test_one_in_the_opening_balances_counts_and_is_owed_like_any_other(): void
    {
        $this->everySettlement(fn () => AccountingExpense::factory()->inOpeningBalances());

        $meta = $this->getJson('/api/accounting/expenses')->assertOk()->json('meta');
        $this->assertSame(['count' => 5, 'amount' => 50_000, 'amount_paid' => 25_000, 'amount_due' => 25_000], $meta['totals']);
        $this->assertSame(['unpaid' => 1, 'partially_paid' => 1, 'paid' => 2, 'overdue' => 1, 'reversed' => 0], $meta['stats']);
        $this->assertSame(3, AccountingExpense::query()->owing()->count());
    }

    #[TestWith(['posted'])]
    #[TestWith(['in_opening_balances'])]
    public function test_a_voided_one_counts_in_no_total_and_reads_reversed(string $state): void
    {
        $this->everySettlement(fn () => AccountingExpense::factory()->voided()->state(['state' => $state]));

        $list = $this->getJson('/api/accounting/expenses')->assertOk();
        $this->assertSame(self::NOTHING, $list->json('meta.totals'));
        $this->assertSame(['unpaid' => 0, 'partially_paid' => 0, 'paid' => 0, 'overdue' => 0, 'reversed' => 5], $list->json('meta.stats'));
        $this->assertSame([0], array_values(array_unique(array_column($list->json('data'), 'amount_due'))));
        $this->assertSame(0, AccountingExpense::query()->owing()->count());
    }

    /** Voided wins: a draft taken back leaves the drafts and still counts nowhere. */
    public function test_a_voided_draft_is_no_longer_a_draft(): void
    {
        $draft = AccountingExpense::factory()->draft()->voided()->create();

        $this->assertSame('reversed', $draft->status());
        $this->assertSame(0, AccountingExpense::query()->withStatus('draft')->count());
        $this->assertSame(0, AccountingExpense::query()->counted()->count());
    }

    /** The filter and the badge agree on every state, settled every way. */
    public function test_each_row_is_in_the_filter_its_status_names_and_the_totals_are_the_rows(): void
    {
        foreach (['posted', 'draft', 'in_opening_balances'] as $state) {
            $this->everySettlement(fn () => AccountingExpense::factory()->state(['state' => $state]));
            $this->everySettlement(fn () => AccountingExpense::factory()->voided()->state(['state' => $state]));
        }

        $rows = AccountingExpense::query()->with(AccountingExpense::STATUS_RELATIONS)->get();
        $this->assertCount(30, $rows);

        foreach (['draft', ...AccountingExpense::STATUSES] as $status) {
            $this->assertSame(
                $rows->filter(fn (AccountingExpense $row): bool => $row->status() === $status)->values()->modelKeys(),
                AccountingExpense::query()->withStatus($status)->orderBy('id')->get()->modelKeys(),
                $status,
            );
        }

        $counted = $rows->filter(fn (AccountingExpense $row): bool => $row->isCounted());
        $this->assertSame([
            'count' => $counted->count(),
            'amount' => (int) $counted->sum('amount'),
            'amount_paid' => $counted->sum(fn (AccountingExpense $row): int => $row->paidAmount()),
            'amount_due' => $rows->sum(fn (AccountingExpense $row): int => $row->amountDue()),
        ], AccountingExpense::listTotals(AccountingExpense::query()));
    }

    public function test_only_a_draft_may_have_no_account(): void
    {
        $draft = AccountingExpense::factory()->draft()->create(['expense_account_id' => null]);
        $this->assertNull($draft->fresh()->expense_account_id);

        foreach (['posted', 'in_opening_balances'] as $state) {
            try {
                AccountingExpense::factory()->create(['state' => $state, 'expense_account_id' => null]);
                $this->fail("A row that is {$state} was stored with no account.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('accounting_expenses_account_unless_draft_chk', $exception->getMessage());
            }
        }
    }

    public function test_a_category_has_a_unique_name_its_account_and_its_expenses(): void
    {
        $category = AccountingExpenseCategory::factory()->create(['name' => 'Utilities', 'created_by' => $this->admin->id]);
        $expense = AccountingExpense::factory()->create(['category_id' => $category->id]);
        AccountingExpenseCategory::factory()->needsAnAccount()->create(['name' => 'Bank charges']);
        AccountingExpenseCategory::factory()->retired()->create(['name' => 'Travel', 'sort_order' => 1]);

        $this->assertSame($this->account('5030'), $category->expenseAccount->id);
        $this->assertSame([$expense->id], $category->expenses->modelKeys());
        $this->assertSame('Utilities', $expense->category->name);
        $this->assertSame(['Bank charges', 'Utilities', 'Travel'], AccountingExpenseCategory::query()->inOrder()->pluck('name')->all());

        $this->expectException(QueryException::class);
        AccountingExpenseCategory::factory()->create(['name' => 'utilities']);
    }

    /**
     * One expense of 10,000 centavos settled each way: owed, late, partly
     * paid, paid in one payment, and paid on the spot.
     *
     * @param  callable(): AccountingExpenseFactory  $factory
     */
    private function everySettlement(callable $factory): void
    {
        // First, because the paid states read the amount.
        $row = fn () => $factory()->state(['amount' => 10_000, 'branch_id' => $this->branch->id]);

        $row()->create();
        $row()->overdue()->create();
        $row()->partiallyPaid()->create();
        $row()->paid()->create();
        $row()->paid()->create(['payment_account_id' => $this->account('1010')]);
    }
}
