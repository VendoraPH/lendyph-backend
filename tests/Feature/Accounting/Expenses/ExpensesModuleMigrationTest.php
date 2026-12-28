<?php

namespace Tests\Feature\Accounting\Expenses;

use App\Models\AccountingExpense;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\PostsJournals;
use Tests\Traits\RecordsEveryKindOfExpense;
use Tests\Traits\SetupLendyPH;

/**
 * The Expenses module's tables and columns: up over expenses recorded before,
 * down, and up again. No row recorded before changes on the way.
 */
class ExpensesModuleMigrationTest extends TestCase
{
    use PostsJournals, RecordsEveryKindOfExpense, SetupLendyPH;

    /** DDL commits the open transaction, so each test gets its own migrate:fresh. */
    protected bool $wrapsEachTestInTransaction = false;

    private const TABLES = ['accounting_expense_categories', 'accounting_expenses', 'accounting_expense_payments'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 12:00:00', 'Asia/Manila'));
        $this->seedAndLogin();
        $this->seedChartOfAccounts();
    }

    public function test_up_down_and_up_again_keep_every_expense_and_figure(): void
    {
        $this->recordEveryKindOfExpense();
        $tables = $this->definitions();
        $figures = $this->everyExpenseFigure();

        $this->down();

        $this->assertFalse(Schema::hasTable('accounting_expense_categories'));
        $this->assertSame([], array_intersect(
            ['state', 'title', 'category_id', 'payment_reference', 'voided_at', 'voided_by', 'void_reason'],
            Schema::getColumnListing('accounting_expenses'),
        ));
        $this->assertFalse(Schema::hasColumn('accounting_expense_payments', 'reference'));
        $this->assertFalse(collect(Schema::getColumns('accounting_expenses'))->firstWhere('name', 'expense_account_id')['nullable']);

        $before = $this->rows();
        $this->up();

        $added = ['state' => 'posted', 'title' => null, 'category_id' => null, 'payment_reference' => null, 'voided_at' => null, 'voided_by' => null, 'void_reason' => null];
        $after = $this->rows();
        foreach ($before['accounting_expenses'] as $index => $row) {
            $this->assertEquals([...$row, ...$added], $after['accounting_expenses'][$index]);
        }
        foreach ($before['accounting_expense_payments'] as $index => $row) {
            $this->assertEquals([...$row, 'reference' => null], $after['accounting_expense_payments'][$index]);
        }

        $this->assertCount(11, $after['accounting_expenses']);
        $this->assertSame($tables, $this->definitions());
        $this->assertSame($figures, $this->everyExpenseFigure());
    }

    public function test_down_is_refused_while_a_row_would_start_to_count(): void
    {
        foreach ([['state' => 'draft'], ['state' => 'in_opening_balances'], ['voided_at' => now()]] as $row) {
            $expense = AccountingExpense::factory()->create($row);
            $tables = $this->definitions();

            try {
                $this->migration('2026_12_28_100100_add_expenses_module_columns_to_accounting_expenses')->down();
                $this->fail('The columns were removed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('1 expense(s) are drafts, in the opening balances or voided', $exception->getMessage());
            }

            $this->assertSame($tables, $this->definitions());
            $expense->delete();
        }
    }

    private function down(): void
    {
        $this->migration('2026_12_28_100100_add_expenses_module_columns_to_accounting_expenses')->down();
        $this->migration('2026_12_28_100000_create_accounting_expense_categories_table')->down();
    }

    private function up(): void
    {
        $this->migration('2026_12_28_100000_create_accounting_expense_categories_table')->up();
        $this->migration('2026_12_28_100100_add_expenses_module_columns_to_accounting_expenses')->up();
    }

    private function migration(string $name): object
    {
        return require database_path("migrations/{$name}.php");
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return collect(['accounting_expenses', 'accounting_expense_payments'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
            ->all();
    }

    /** Each table as MySQL would create it, without its next id. @return list<string> */
    private function definitions(): array
    {
        return array_map(
            fn (string $table): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', DB::selectOne("show create table `{$table}`")->{'Create Table'}),
            self::TABLES,
        );
    }
}
