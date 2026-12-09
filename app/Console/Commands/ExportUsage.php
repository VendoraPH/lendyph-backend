<?php

namespace App\Console\Commands;

use App\Services\Billing\UsageReport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The monthly usage export for Vendora's CRM (Existing Loans plan §4, D6), the
 * same CSV as Settings → Usage's export (`GET /usage/export`), written to
 * standard output so no file is left on the server: billing metadata only,
 * ending with its SHA-256 checksum line. Audited as a system change.
 *
 *   php artisan usage:export --month=2026-12 > usage-2026-12.csv
 */
#[Signature('usage:export
    {--month= : The billing month, YYYY-MM (Manila)}')]
#[Description('Print a month\'s billable events as the CSV the CRM reads, with its SHA-256 checksum')]
class ExportUsage extends Command
{
    public function handle(UsageReport $report): int
    {
        $month = $this->option('month');

        if (! UsageReport::isMonth($month)) {
            $this->error(UsageReport::MONTH_REFUSAL);

            return self::FAILURE;
        }

        $this->output->write($report->export((string) $month, null)['csv']);

        return self::SUCCESS;
    }
}
