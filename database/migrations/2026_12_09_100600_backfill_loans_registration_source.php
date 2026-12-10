<?php

use App\Services\ExistingLoans\RegistrationSourceBackfill;
use Illuminate\Database\Migrations\Migration;

/**
 * The `registration_source` backfill (plan §2.1, D1): loans the Data Import or
 * the Add Existing Loan quick entry brought in (`external_loan_no` or
 * `imported_arrears_baseline` set, no registration) read `csv_import`. A data
 * fix: idempotent, one system audit row with the count when anything changes,
 * previewed with `php artisan loans:backfill-registration-source --dry-run`.
 * No money column is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(RegistrationSourceBackfill::class)->run(dryRun: false);
    }

    /** Nothing to undo: the column itself goes with 2026_12_09_100100's down(). */
    public function down(): void {}
};
