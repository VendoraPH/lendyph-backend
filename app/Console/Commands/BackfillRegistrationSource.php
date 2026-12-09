<?php

namespace App\Console\Commands;

use App\Services\ExistingLoans\RegistrationSourceBackfill;
use Illuminate\Console\Command;

/**
 * Marks loans the Data Import or the Add Existing Loan quick entry brought in
 * as `registration_source` = `csv_import` (Existing Loans plan D1). Migration
 * 2026_12_09_100600 runs it once; preview with --dry-run.
 */
class BackfillRegistrationSource extends Command
{
    protected $signature = 'loans:backfill-registration-source {--dry-run : List the count and write nothing}';

    protected $description = 'Mark imported and quick-entry loans as brought in by the Data Import (registration_source = csv_import)';

    public function handle(RegistrationSourceBackfill $backfill): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $count = $backfill->run($dryRun);
        $loans = $count === 1 ? '1 loan' : "{$count} loans";

        $this->info($dryRun
            ? "Dry run: {$loans} would be marked as imported. Nothing was written."
            : "{$loans} marked as imported.");

        return self::SUCCESS;
    }
}
