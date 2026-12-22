<?php

namespace Tests\Traits;

use App\Models\AccountingJournal;
use App\Models\AccountingPeriod;
use App\Models\CsvImportRun;
use App\Models\ModuleSwitch;
use App\Models\ShareCapitalLedger;
use App\Services\Accounting\OpeningBalancePoster;
use App\Services\CsvImport\CsvImportProcessor;
use App\Services\CsvImport\CsvImportSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;

/**
 * Share capital imports with the books started, for a test that also uses
 * SetupLendyPH and PostsJournals.
 */
trait ImportsShareCapital
{
    /** Vendora CRM's switch, off unless a test turns it on. */
    protected function postImportsToTheBooks(bool $on = true): void
    {
        ModuleSwitch::query()->updateOrCreate(['key' => 'share_capital_import_journals'], ['enabled' => $on]);
    }

    /** Opening balances as of `$asOf` that hold `$shareCapital` centavos of share capital. */
    protected function finaliseOpeningBalances(string $asOf, int $shareCapital = 100000): AccountingJournal
    {
        return app(OpeningBalancePoster::class)->post([
            ['account_id' => $this->account('1010'), 'debit' => $shareCapital, 'credit' => 0],
            ['account_id' => $this->account('3060'), 'debit' => 0, 'credit' => $shareCapital],
        ], $asOf, ['reference' => OpeningBalancePoster::REFERENCE], null, $this->admin->id);
    }

    protected function closeMonth(string $date): AccountingPeriod
    {
        return AccountingPeriod::query()->create(AccountingPeriod::attributesForMonth(CarbonImmutable::parse($date)) + [
            'status' => 'closed', 'closed_at' => now(), 'closed_by' => $this->admin->id,
        ]);
    }

    /**
     * Imports these rows (account, date, reference, type, amount) through the
     * API and the import pass, as a share-capital-only run.
     *
     * @param  list<list<string>>  $rows
     */
    protected function importShareCapital(array $rows): CsvImportRun
    {
        $csv = implode(',', CsvImportSchema::labels(CsvImportSchema::SHARE_CAPITAL))."\n"
            .implode('', array_map(static fn (array $row): string => implode(',', [...$row, ''])."\n", $rows));

        $runId = (int) $this->postJson('/api/imports', [
            'branch_id' => $this->branch->id,
            'files' => ['share_capital' => ['filename' => 'share-capital.csv', 'size_bytes' => strlen($csv), 'sha256' => hash('sha256', $csv)]],
        ])->assertCreated()->json('run.id');

        $this->post("/api/imports/{$runId}/files/share_capital/chunks/0", [
            'sha256' => hash('sha256', $csv),
            'chunk' => UploadedFile::fake()->createWithContent('chunk0.part', $csv),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/imports/{$runId}/assemble")->assertOk();

        $run = CsvImportRun::findOrFail($runId);
        $processor = new CsvImportProcessor;

        for ($tick = 0; $tick < 20 && ! $processor->advance($run)->idle; $tick++) {
            $run->refresh();
        }

        $this->assertSame('completed', $run->refresh()->phase);

        return $run;
    }

    protected function entry(string $reference): ShareCapitalLedger
    {
        return ShareCapitalLedger::query()->where('reference_number', $reference)->sole();
    }

    protected function journalOf(ShareCapitalLedger $entry): ?AccountingJournal
    {
        return AccountingJournal::query()
            ->where('postable_type', ShareCapitalLedger::class)
            ->where('postable_id', $entry->id)
            ->where('source', 'share_capital')
            ->first();
    }

    /** @return array<string, array{int, int}> account code => [debit, credit], in centavos */
    protected function linesOf(AccountingJournal $journal): array
    {
        return $journal->lines()->with('account')->get()
            ->mapWithKeys(fn ($line): array => [$line->account->code => [(int) $line->debit, (int) $line->credit]])
            ->all();
    }
}
