<?php

namespace Tests\Feature\CsvImport;

use App\Exceptions\CannotPostToTheBooksException;
use App\Models\AccountingAccount;
use App\Models\AccountingJournal;
use App\Models\Borrower;
use App\Models\CsvImportRow;
use App\Models\ShareCapitalLedger;
use App\Services\Accounting\AutomaticPoster;
use App\Services\Accounting\CashFlowStatementBuilder;
use App\Services\Accounting\TrialBalanceBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\ImportsShareCapital;
use Tests\Traits\PostsJournals;
use Tests\Traits\SetupLendyPH;

/**
 * Imported share capital in the books (CRM task LLMP-7), behind the switch
 * `share_capital_import_journals`: an entry dated after the finalised opening
 * balances posts Dr 3050 / Cr 3060 on its own date, reversed for a
 * withdrawal, and never touches cash. Any other entry posts nothing, because
 * the opening balances hold it or will.
 */
class ShareCapitalImportJournalsTest extends TestCase
{
    use ImportsShareCapital, PostsJournals, SetupLendyPH;

    private const OPENING = '2026-08-31';

    private Borrower $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Storage::fake('private');
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00', 'Asia/Manila'));
        $this->member = Borrower::factory()->create(['branch_id' => $this->branch->id, 'external_account_no' => 'SC-7']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_entries_dated_after_the_opening_balances_post_and_never_to_cash(): void
    {
        $this->startBooks();
        $cash = $this->cashBalance();

        $this->importShareCapital([
            ['SC-7', '2026-08-30', 'OR-1', 'Contribution', '700.00'],
            ['SC-7', self::OPENING, 'OR-2', 'Contribution', '300.00'],
            ['SC-7', '2026-09-01', 'OR-3', 'Contribution', '500.25'],
            ['SC-7', '2026-10-05', 'OR-4', 'Withdrawal', '200.00'],
        ]);

        $this->assertNull($this->journalOf($this->entry('OR-1')));
        $this->assertNull($this->journalOf($this->entry('OR-2')), 'the opening balances hold their own date');

        $entry = $this->entry('OR-3');
        $journal = $this->journalOf($entry);
        $this->assertNotNull($journal);
        $this->assertSame(['3050' => [50025, 0], '3060' => [0, 50025]], $this->linesOf($journal));
        $this->assertSame('2026-09-01', $journal->date->toDateString());
        $this->assertSame('2026-11-24', $journal->posted_at->toDateString(), 'when it was entered is kept apart');
        $this->assertSame([$this->branch->id, $entry->reference, 'posted', $this->admin->id], [$journal->branch_id, $journal->reference, $journal->status, $journal->posted_by]);
        $this->assertSame("Imported share capital contribution — {$entry->reference}", $journal->description);

        $withdrawal = $this->journalOf($this->entry('OR-4'));
        $this->assertSame(['3060' => [20000, 0], '3050' => [0, 20000]], $this->linesOf($withdrawal));
        $this->assertSame('2026-10-05', $withdrawal->date->toDateString());

        $this->assertSame($cash, $this->cashBalance());
        $flow = app(CashFlowStatementBuilder::class)->build('2026-09-01', '2026-11-30');
        $this->assertSame([0, 0, true], [$flow['net_change'], $flow['financing']['total'], $flow['is_reconciled']]);
        $report = $this->getJson('/api/reports/cash-flow?date_from=2026-09-01&date_to=2026-11-30')->assertOk()->json('data');
        $this->assertEquals([0, 0, 500.25, 200], [$report['inflows']['total'], $report['outflows']['total'], $report['non_cash']['share_capital_imported_credit'], $report['non_cash']['share_capital_imported_debit']]);
    }

    public function test_the_books_share_capital_equals_the_ledger_and_the_control_agrees_by_branch(): void
    {
        $this->startBooks();

        $run = $this->importShareCapital([
            ['SC-7', self::OPENING, 'OR-1', 'Contribution', '1000.00'],
            ['SC-7', '2026-09-15', 'OR-2', 'Contribution', '200.00'],
            ['SC-7', '2026-09-20', 'OR-3', 'Withdrawal', '50.00'],
        ]);

        $line = collect(app(TrialBalanceBuilder::class)->build('2026-11-24')['rows'])->firstWhere('account_code', '3060');
        $this->assertSame((int) round((float) ShareCapitalLedger::query()->sum(DB::raw('credit - debit')) * 100), (int) $line['credit'] - (int) $line['debit']);
        $this->assertSame([100000, 100000], $this->control('No branch'));
        $this->assertSame([15000, 15000], $this->control($this->branch->name));

        $gaps = collect($this->getJson('/api/accounting/ledger-gaps?kind=share_capital')->assertOk()->json('data'));
        $this->assertSame([$this->entry('OR-1')->id], $gaps->pluck('record_id')->all());

        $audit = DB::table('audit_logs')->where('action', 'csv_import_completed')->where('auditable_id', $run->id)->sole();
        $this->assertSame(2, json_decode((string) $audit->new_values, true)['share_capital_journals'], 'the run\'s one audit row counts its journals');
    }

    public function test_nothing_posts_while_the_opening_balances_are_not_finalised(): void
    {
        $this->postImportsToTheBooks();
        $this->importShareCapital([['SC-7', '2026-09-01', 'OR-1', 'Contribution', '100.00']]);

        $this->seedChartOfAccounts();
        $this->draftJournal([
            ['account_id' => $this->account('1010'), 'debit' => 10000, 'credit' => 0],
            ['account_id' => $this->account('3060'), 'debit' => 0, 'credit' => 10000],
        ], ['source' => 'opening_balance', 'date' => self::OPENING]);
        $this->importShareCapital([['SC-7', '2026-09-02', 'OR-2', 'Contribution', '100.00']]);

        $this->assertSame(2, ShareCapitalLedger::query()->where('is_imported', true)->count());
        $this->assertSame(0, AccountingJournal::query()->where('source', 'share_capital')->count());
    }

    public function test_with_the_switch_off_an_import_posts_nothing_even_into_a_closed_month(): void
    {
        $this->startBooks();
        $this->postImportsToTheBooks(false);
        $this->closeMonth('2026-09-01');

        $this->importShareCapital([['SC-7', '2026-09-01', 'OR-1', 'Contribution', '100.00']]);

        $this->assertNull($this->journalOf($this->entry('OR-1')));
    }

    public function test_the_same_file_again_posts_nothing_twice(): void
    {
        $this->startBooks();
        $rows = [['SC-7', '2026-09-01', 'OR-1', 'Contribution', '100.00'], ['SC-7', '2026-09-01', '', 'Contribution', '75.00']];

        $this->importShareCapital($rows);
        $this->importShareCapital($rows);

        $this->assertSame(2, ShareCapitalLedger::query()->count());
        $this->assertSame(2, AccountingJournal::query()->where('source', 'share_capital')->count());
    }

    public function test_a_row_the_books_refuse_is_not_imported_and_the_others_are(): void
    {
        $this->startBooks();
        $this->closeMonth('2026-09-01');

        $run = $this->importShareCapital([
            ['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00'],
            ['SC-7', '2026-10-10', 'OR-2', 'Contribution', '250.00'],
        ]);

        $this->assertSame(['OR-2'], ShareCapitalLedger::query()->pluck('reference_number')->all(), 'no ledger row without its journal');
        $this->assertNotNull($this->journalOf($this->entry('OR-2')));

        $refused = CsvImportRow::query()->whereIn('csv_import_file_id', $run->files->pluck('id'))->where('result', 'failed')->sole();
        $this->assertSame('books_refused', $refused->result_category);
        $this->assertStringContainsString('September 2026 — a period that was closed', $refused->result_message);
        $this->assertNull($refused->share_capital_ledger_id);
    }

    public function test_a_missing_account_refuses_the_row_in_words(): void
    {
        $this->startBooks();
        AccountingAccount::query()->where('code', '3050')->update(['code' => '3051']);

        $run = $this->importShareCapital([['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00']]);

        $this->assertSame(0, ShareCapitalLedger::query()->count());
        $this->assertStringContainsString('3050 Opening Balance Equity, which is not in the chart of accounts', $this->failure($run->files->first()->id));

        AccountingAccount::query()->where('code', '3051')->update(['code' => '3050']);
        DB::table('accounting_account_mappings')->where('role', 'share_capital')->delete();

        $run = $this->importShareCapital([['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00']]);

        $this->assertSame(0, ShareCapitalLedger::query()->count());
        $this->assertStringContainsString('which has not been set', $this->failure($run->files->first()->id));
    }

    public function test_a_chunk_that_rolls_back_leaves_one_journal_for_the_row_written_again(): void
    {
        $this->startBooks();
        ShareCapitalLedger::creating(function (ShareCapitalLedger $entry): void {
            if ($entry->reference_number === 'OR-2') {
                throw new RuntimeException('The database went away.');
            }
        });

        $this->importShareCapital([
            ['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00'],
            ['SC-7', '2026-09-11', 'OR-2', 'Contribution', '100.00'],
        ]);

        $this->assertSame(['OR-1'], ShareCapitalLedger::query()->pluck('reference_number')->all());
        $this->assertSame([$this->entry('OR-1')->id], AccountingJournal::query()->where('source', 'share_capital')->pluck('postable_id')->all());
    }

    public function test_a_journal_reversed_by_hand_moves_no_cash_and_the_file_again_posts_no_second_one(): void
    {
        $this->startBooks();
        $rows = [['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00']];
        $this->importShareCapital($rows);
        $journal = $this->journalOf($this->entry('OR-1'));
        $cash = $this->cashBalance();

        $this->postJson("/api/accounting/journals/{$journal->id}/reverse", ['reason' => 'Posted in error'])->assertCreated();
        $this->importShareCapital($rows);

        $this->assertSame('reversed', $journal->refresh()->status);
        $this->assertSame(['3050' => [0, 10000], '3060' => [10000, 0]], $this->linesOf($journal->reversedBy));
        $this->assertSame($cash, $this->cashBalance());
        $this->assertSame(1, AccountingJournal::query()->where('source', 'share_capital')->count());
        $this->assertSame([10000, 0], $this->control($this->branch->name), 'the entry stands with no book side, and the control says so');
    }

    public function test_the_control_counts_an_entry_with_a_journal_in_its_branch_whatever_its_date(): void
    {
        $this->startBooks();
        $this->importShareCapital([['SC-7', '2026-08-01', 'OR-1', 'Contribution', '1000.00']]);
        $this->assertSame([100000, 100000], $this->control('No branch'));

        $journal = app(AutomaticPoster::class)->importedShareCapital($this->entry('OR-1'), $this->admin->id);
        $this->assertSame([100000, 100000], $this->control($this->branch->name));
        $this->assertSame([0, 100000], $this->control('No branch'));

        $this->postJson("/api/accounting/journals/{$journal->id}/reverse", ['date' => '2026-08-31'])->assertCreated();
        $this->assertSame([0, 0], $this->control($this->branch->name), 'reversed, it is back with the opening balances');
        $this->assertSame([100000, 100000], $this->control('No branch'));
    }

    public function test_an_entry_recorded_in_lendy_still_posts_to_cash_and_never_as_imported(): void
    {
        $this->startBooks();
        $this->postJson('/api/share-capital/ledger', ['borrower_id' => $this->member->id, 'date' => '2026-11-24', 'description' => 'Contribution', 'type' => 'credit', 'amount' => 300])
            ->assertCreated();
        $entry = ShareCapitalLedger::query()->sole();

        $this->assertSame(['1010' => [30000, 0], '3060' => [0, 30000]], $this->linesOf($this->journalOf($entry)));

        $this->expectException(CannotPostToTheBooksException::class);
        $this->expectExceptionMessage("{$entry->reference} was recorded in Lendy, not imported");
        app(AutomaticPoster::class)->importedShareCapital($entry, $this->admin->id);
    }

    private function startBooks(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances(self::OPENING);
        $this->postImportsToTheBooks();
    }

    private function cashBalance(): int
    {
        return array_sum(app(TrialBalanceBuilder::class)->signedBalances('2026-12-31', null, AccountingAccount::query()->whereNotNull('cash_kind')->pluck('id')->all()));
    }

    private function failure(int $fileId): string
    {
        return (string) CsvImportRow::query()->where('csv_import_file_id', $fileId)->where('result_category', 'books_refused')->sole()->result_message;
    }

    /** @return array{int, int} the row's subledger and books, in centavos */
    private function control(string $branch): array
    {
        $this->app['cache']->flush();
        $row = collect($this->getJson('/api/dashboard/executive/share-capital-control?as_of=2026-11-24')->assertOk()->json('data.rows'))->firstWhere('branch_name', $branch);

        return [$row['subledger'], $row['books']];
    }
}
