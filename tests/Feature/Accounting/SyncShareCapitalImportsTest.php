<?php

namespace Tests\Feature\Accounting;

use App\Models\AccountingJournal;
use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\Branch;
use App\Models\ShareCapitalLedger;
use App\Services\Accounting\TrialBalanceBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Traits\ImportsShareCapital;
use Tests\Traits\PostsJournals;
use Tests\Traits\SetupLendyPH;

/**
 * `accounting:sync-share-capital-imports` (LLMP-7): the journals of share
 * capital imported before its switch was on. A preview unless `--commit`,
 * once per entry however often it runs, and never a change to the ledger.
 */
class SyncShareCapitalImportsTest extends TestCase
{
    use ImportsShareCapital, PostsJournals, SetupLendyPH;

    private const OPENING = '2026-08-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Storage::fake('private');
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00', 'Asia/Manila'));
        Borrower::factory()->create(['branch_id' => $this->branch->id, 'external_account_no' => 'SC-7', 'first_name' => 'Zenaida', 'last_name' => 'Quizon']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_preview_writes_nothing_and_the_commit_posts_each_entry_once(): void
    {
        $this->startBooks();
        $this->importBeforeTheSwitch([
            ['SC-7', self::OPENING, 'OR-1', 'Contribution', '1000.00'],
            ['SC-7', '2026-09-01', 'OR-2', 'Contribution', '500.25'],
            ['SC-7', '2026-10-05', 'OR-3', 'Withdrawal', '200.00'],
        ]);
        $ledger = DB::table('share_capital_ledger')->orderBy('id')->get()->all();

        [$code, $preview] = $this->sync();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Would post '.$this->entry('OR-2')->reference.', 2026-09-01, contribution of ₱500.25', $preview);
        $this->assertStringContainsString('Imported entries reviewed: 3 (contributions ₱1,500.25, withdrawals ₱200.00)', $preview);
        $this->assertStringContainsString('To post: 2 (contributions ₱500.25, withdrawals ₱200.00)', $preview);
        $this->assertStringContainsString('Left out, already in the opening balances: 1 (contributions ₱1,000.00, withdrawals ₱0.00)', $preview);
        $this->assertStringContainsString('Preview only', $preview);
        $this->assertSame(0, $this->journals());

        [$code, $commit] = $this->sync(true);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Posted: 2 (contributions ₱500.25, withdrawals ₱200.00)', $commit);
        $this->assertStringNotContainsStringIgnoringCase('Quizon', $preview.$commit);

        $journal = $this->journalOf($this->entry('OR-2'));
        $this->assertSame(['3050' => [50025, 0], '3060' => [0, 50025]], $this->linesOf($journal));
        $this->assertSame(['2026-09-01', $this->branch->id, null], [$journal->date->toDateString(), $journal->branch_id, $journal->posted_by]);
        $this->assertSame(['3060' => [20000, 0], '3050' => [0, 20000]], $this->linesOf($this->journalOf($this->entry('OR-3'))));

        $audit = AuditLog::query()->where('auditable_type', AccountingJournal::class)->where('auditable_id', $journal->id)->sole();
        $this->assertNull($audit->user_id, 'a system change');
        $this->assertStringContainsString("System change by accounting:sync-share-capital-imports: posted {$journal->journal_no} for imported share capital {$this->entry('OR-2')->reference}", $audit->description);

        [, $again] = $this->sync(true);
        $this->assertStringContainsString('Already posted: 2 (contributions ₱500.25, withdrawals ₱200.00)', $again);
        $this->assertStringContainsString('Posted: 0 ', $again);
        $this->assertSame(2, $this->journals());
        $this->assertEquals($ledger, DB::table('share_capital_ledger')->orderBy('id')->get()->all(), 'no ledger row changed');

        $line = collect(app(TrialBalanceBuilder::class)->build('2026-11-24')['rows'])->firstWhere('account_code', '3060');
        $this->assertSame((int) round((float) ShareCapitalLedger::query()->sum(DB::raw('credit - debit')) * 100), (int) $line['credit'] - (int) $line['debit']);
    }

    public function test_the_commit_is_refused_while_the_switch_is_off(): void
    {
        $this->startBooks();
        $this->importBeforeTheSwitch([['SC-7', '2026-09-01', 'OR-1', 'Contribution', '100.00']]);
        $this->postImportsToTheBooks(false);

        [$code, $output] = $this->sync(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('"Imported share capital: post to the books" is off for this site', $output);
        $this->assertSame(0, $this->journals());
        $this->assertStringContainsString('To post: 1 ', $this->sync()[1], 'the preview still shows what it would do');
    }

    public function test_nothing_posts_with_no_books_or_unfinalised_opening_balances(): void
    {
        $this->importBeforeTheSwitch([['SC-7', '2026-09-01', 'OR-1', 'Contribution', '100.00']]);

        $this->assertStringContainsString('Left out, no chart of accounts yet: 1 ', $this->sync(true)[1]);

        $this->seedChartOfAccounts();
        $this->assertStringContainsString('Left out, the opening balances are not finalised: 1 ', $this->sync(true)[1]);
        $this->assertSame(0, $this->journals());
    }

    public function test_an_entry_in_a_closed_month_is_listed_never_forced_and_posts_once_it_reopens(): void
    {
        $this->startBooks();
        $this->importBeforeTheSwitch([
            ['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00'],
            ['SC-7', '2026-10-10', 'OR-2', 'Contribution', '250.00'],
        ]);
        $period = $this->closeMonth('2026-09-01');
        $listed = 'Not posted '.$this->entry('OR-1')->reference.', 2026-09-10, contribution of ₱100.00: ';

        foreach ([$this->sync()[1], $this->sync(true)[1]] as $output) {
            $this->assertStringContainsString($listed, $output);
            $this->assertStringContainsString('September 2026 — a period that was closed', $output);
            $this->assertStringContainsString('Refused by the books, listed above: 1 (contributions ₱100.00, withdrawals ₱0.00)', $output);
        }

        $this->assertNull($this->journalOf($this->entry('OR-1')));
        $this->assertNotNull($this->journalOf($this->entry('OR-2')));

        $period->update(['status' => 'open']);
        $this->sync(true);
        $this->assertSame('2026-09-10', $this->journalOf($this->entry('OR-1'))->date->toDateString());
    }

    public function test_an_entry_in_a_closed_branch_is_listed(): void
    {
        $this->startBooks();
        $this->importBeforeTheSwitch([['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00']]);
        DB::table('branches')->where('id', $this->branch->id)->update(['status' => Branch::STATUS_CLOSED]);

        foreach ([$this->sync()[1], $this->sync(true)[1]] as $output) {
            $this->assertStringContainsString('is closed, so no imported share capital can be posted there', $output);
        }

        $this->assertSame(0, $this->journals());
    }

    public function test_a_reversed_journal_counts_as_posted_and_entries_recorded_in_lendy_are_not_reviewed(): void
    {
        $this->startBooks();
        $this->importBeforeTheSwitch([['SC-7', '2026-09-10', 'OR-1', 'Contribution', '100.00']]);
        $this->postJson('/api/share-capital/ledger', ['borrower_id' => Borrower::query()->where('external_account_no', 'SC-7')->value('id'), 'date' => '2026-11-24', 'description' => 'Contribution', 'type' => 'credit', 'amount' => 300])
            ->assertCreated();
        $this->sync(true);
        $this->postJson('/api/accounting/journals/'.$this->journalOf($this->entry('OR-1'))->id.'/reverse', ['reason' => 'Posted in error'])->assertCreated();

        $output = $this->sync(true)[1];

        $this->assertStringContainsString('Imported entries reviewed: 1 ', $output);
        $this->assertStringContainsString('Already posted: 1 ', $output);
        $this->assertSame(2, $this->journals(), 'the entry\'s, and the cash entry\'s own');
        $this->assertSame('reversed', $this->journalOf($this->entry('OR-1'))->status);
    }

    private function startBooks(): void
    {
        $this->seedChartOfAccounts();
        $this->finaliseOpeningBalances(self::OPENING);
    }

    /** @param  list<list<string>>  $rows */
    private function importBeforeTheSwitch(array $rows): void
    {
        $this->postImportsToTheBooks(false);
        $this->importShareCapital($rows);
        $this->postImportsToTheBooks();
    }

    /** @return array{int, string} the exit code and the output */
    private function sync(bool $commit = false): array
    {
        return [Artisan::call('accounting:sync-share-capital-imports', $commit ? ['--commit' => true] : []), Artisan::output()];
    }

    private function journals(): int
    {
        return AccountingJournal::query()->where('source', 'share_capital')->count();
    }
}
