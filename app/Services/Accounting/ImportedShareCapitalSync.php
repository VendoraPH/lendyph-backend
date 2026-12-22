<?php

namespace App\Services\Accounting;

use App\Exceptions\CannotPostToTheBooksException;
use App\Models\AccountingJournal;
use App\Models\Borrower;
use App\Models\ShareCapitalLedger;
use App\Services\AuditLogService;
use App\Services\BranchAttribution;
use App\Services\Branches\BranchRowLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The journals of share capital imported before its switch was on (LLMP-7).
 *
 * Every imported entry is reviewed: one ImportedShareCapitalRule leaves out
 * posts nothing, and one with a share capital journal, posted or reversed,
 * counts as already posted, so a reversal made by hand stands and a second
 * run posts nothing twice.
 *
 * Each entry is its own transaction, locked in the order every share capital
 * write takes: the branch row, the member's row, the ledger row, then the
 * journal's own locks. It is checked again under them. What the books refuse
 * is reported with its reason and never forced. A ledger row is never changed.
 */
final class ImportedShareCapitalSync
{
    public const ALREADY_POSTED = 'already_posted';

    public const POSTED = 'posted';

    public const REFUSED = 'refused';

    private const CHUNK = 200;

    private const BRANCH_CONSEQUENCE = 'no imported share capital can be posted there';

    private const CHANGED = 'Its branch changed while it was being posted. Run the command again.';

    public function __construct(private readonly AutomaticPoster $poster, private readonly PeriodGuard $periods) {}

    /**
     * @param  bool  $commit  false only says what would happen, and writes nothing
     * @return array{outcomes: array<string, array{entries: int, credit: int, debit: int}>, lines: list<array{outcome: string, reference: string, date: string, credit: int, debit: int, journal_no: string|null, reason: string|null}>} the totals by outcome (`posted`, `already_posted`, `refused` or a reason of ImportedShareCapitalRule), and each entry posted or refused; centavos
     */
    public function run(bool $commit): array
    {
        $outcomes = [];
        $lines = [];

        ShareCapitalLedger::query()->where('is_imported', true)->chunkById(self::CHUNK, function ($rows) use ($commit, &$outcomes, &$lines): void {
            foreach ($rows as $row) {
                $result = $commit ? $this->post($row) : $this->preview($row);
                $amounts = [
                    'credit' => (int) Money::toCentavos((string) ($row->credit ?? '0')),
                    'debit' => (int) Money::toCentavos((string) ($row->debit ?? '0')),
                ];

                $outcomes[$result['outcome']] ??= ['entries' => 0, 'credit' => 0, 'debit' => 0];
                $outcomes[$result['outcome']]['entries']++;
                $outcomes[$result['outcome']]['credit'] += $amounts['credit'];
                $outcomes[$result['outcome']]['debit'] += $amounts['debit'];

                if (in_array($result['outcome'], [self::POSTED, self::REFUSED], true)) {
                    $lines[] = [...$result, ...$amounts, 'reference' => (string) $row->reference, 'date' => $row->date->toDateString()];
                }
            }
        });

        return ['outcomes' => $outcomes, 'lines' => $lines];
    }

    /** @return array{outcome: string, journal_no: string|null, reason: string|null} */
    private function post(ShareCapitalLedger $listed): array
    {
        $branchId = $this->branchOf($listed);

        try {
            return DB::transaction(function () use ($listed, $branchId): array {
                BranchRowLock::lock(['branch' => $branchId], ['branch' => self::BRANCH_CONSEQUENCE]);
                Borrower::query()->whereKey($listed->borrower_id)->sharedLock()->first(['id']);
                $row = ShareCapitalLedger::query()->whereKey($listed->id)->lockForUpdate()->first();

                if ($row === null || $this->branchOf($row) !== $branchId) {
                    return self::result(self::REFUSED, reason: self::CHANGED);
                }

                $handled = $this->handled($row);

                if ($handled !== null) {
                    return self::result($handled);
                }

                // One audit row, as a system change, in place of the model's own.
                $journal = AuditLogService::withoutModelAuditing(fn (): ?AccountingJournal => $this->poster->importedShareCapital($row, null));
                AuditLogService::log(
                    'created',
                    $journal,
                    null,
                    ['journal_no' => $journal->journal_no, 'date' => $row->date->toDateString(), 'reference' => $row->reference, 'amount_centavos' => (int) $journal->lines()->sum('debit')],
                    "System change by accounting:sync-share-capital-imports: posted {$journal->journal_no} for imported share capital {$row->reference}.",
                    asSystem: true,
                );

                return self::result(self::POSTED, $journal->journal_no);
            }, 3);
        } catch (CannotPostToTheBooksException|ValidationException $refused) {
            return self::result(self::REFUSED, reason: self::words($refused));
        }
    }

    /**
     * What post() would do, from reads alone.
     *
     * @return array{outcome: string, journal_no: string|null, reason: string|null}
     */
    private function preview(ShareCapitalLedger $row): array
    {
        $handled = $this->handled($row);

        if ($handled !== null) {
            return self::result($handled);
        }

        try {
            DB::transaction(function () use ($row): void {
                BranchRowLock::lock(['branch' => $this->branchOf($row)], ['branch' => self::BRANCH_CONSEQUENCE]);
                $this->poster->importedShareCapitalPosting($row);
                $this->periods->assertOpen($row->date->toDateString());
            });
        } catch (CannotPostToTheBooksException|ValidationException $refused) {
            return self::result(self::REFUSED, reason: self::words($refused));
        }

        return self::result(self::POSTED);
    }

    /** Why there is nothing to post for this entry, or null when there is. */
    private function handled(ShareCapitalLedger $row): ?string
    {
        $posted = AccountingJournal::query()
            ->where('postable_type', $row->getMorphClass())
            ->where('postable_id', $row->id)
            ->where('source', 'share_capital')
            ->exists();

        return $posted ? self::ALREADY_POSTED : ImportedShareCapitalRule::read()->skips($row->date->toDateString());
    }

    private function branchOf(ShareCapitalLedger $row): ?int
    {
        $branchId = $row->branch_id ?? BranchAttribution::shareCapitalPostingBranch($row);

        return $branchId === null ? null : (int) $branchId;
    }

    private static function words(CannotPostToTheBooksException|ValidationException $refused): string
    {
        return (string) collect($refused->errors())->flatten()->first();
    }

    /** @return array{outcome: string, journal_no: string|null, reason: string|null} */
    private static function result(string $outcome, ?string $journalNo = null, ?string $reason = null): array
    {
        return ['outcome' => $outcome, 'journal_no' => $journalNo, 'reason' => $reason];
    }
}
