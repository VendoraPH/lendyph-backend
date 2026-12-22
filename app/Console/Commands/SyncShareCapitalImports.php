<?php

namespace App\Console\Commands;

use App\Services\Accounting\ImportedShareCapitalRule;
use App\Services\Accounting\ImportedShareCapitalSync;
use App\Services\Accounting\Money;
use App\Services\Modules\FeatureSwitches;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Posts the journals of share capital imported before its switch was on
 * ({@see ImportedShareCapitalSync}). Prints references and amounts, never a
 * member's name, since its output ends up in deploy and run logs.
 */
#[Signature('accounting:sync-share-capital-imports {--commit : Post the journals; without it nothing is written}')]
#[Description('Preview, or post with --commit, the journals of share capital brought in by Data Import before its switch was on')]
class SyncShareCapitalImports extends Command
{
    private const LEFT_OUT = [
        ImportedShareCapitalRule::NO_BOOKS => 'Left out, no chart of accounts yet',
        ImportedShareCapitalRule::NOT_FINALISED => 'Left out, the opening balances are not finalised',
        ImportedShareCapitalRule::IN_OPENING_BALANCES => 'Left out, already in the opening balances',
    ];

    public function handle(ImportedShareCapitalSync $sync, FeatureSwitches $switches): int
    {
        $commit = (bool) $this->option('commit');

        if ($commit && ! $switches->enabled(ImportedShareCapitalRule::SWITCH)) {
            $this->error('"'.FeatureSwitches::EDITABLE[ImportedShareCapitalRule::SWITCH]['label'].'" is off for this site, so nothing was posted. Switch it on first, or run without --commit for a preview.');

            return self::FAILURE;
        }

        ['outcomes' => $outcomes, 'lines' => $lines] = $sync->run($commit);

        foreach ($lines as $line) {
            $entry = sprintf('%s, %s, %s of %s', $line['reference'], $line['date'], $line['credit'] > 0 ? 'contribution' : 'withdrawal', Money::format(max($line['credit'], $line['debit'])));

            match (true) {
                $line['outcome'] === ImportedShareCapitalSync::REFUSED => $this->warn("  Not posted {$entry}: {$line['reason']}"),
                $commit => $this->line("  Posted {$entry}, as {$line['journal_no']}"),
                default => $this->line("  Would post {$entry}"),
            };
        }

        $none = ['entries' => 0, 'credit' => 0, 'debit' => 0];
        $this->total('Imported entries reviewed', [
            'entries' => array_sum(array_column($outcomes, 'entries')),
            'credit' => array_sum(array_column($outcomes, 'credit')),
            'debit' => array_sum(array_column($outcomes, 'debit')),
        ]);
        $this->total('Already posted', $outcomes[ImportedShareCapitalSync::ALREADY_POSTED] ?? $none);
        $this->total($commit ? 'Posted' : 'To post', $outcomes[ImportedShareCapitalSync::POSTED] ?? $none);

        foreach ([...self::LEFT_OUT, ImportedShareCapitalSync::REFUSED => 'Refused by the books, listed above'] as $outcome => $label) {
            if (isset($outcomes[$outcome])) {
                $this->total($label, $outcomes[$outcome]);
            }
        }

        if (! $commit) {
            $this->info('Preview only: nothing was written. Run again with --commit to post.');
        }

        return self::SUCCESS;
    }

    /** @param  array{entries: int, credit: int, debit: int}  $total */
    private function total(string $label, array $total): void
    {
        $this->info(sprintf('%s: %d (contributions %s, withdrawals %s)', $label, $total['entries'], Money::format($total['credit']), Money::format($total['debit'])));
    }
}
