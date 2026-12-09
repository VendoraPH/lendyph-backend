<?php

namespace App\Services\ExistingLoans;

use App\Models\Loan;
use App\Services\AuditLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The `registration_source` backfill (Existing Loans plan §2.1, D1): a loan
 * the Data Import or the Add Existing Loan quick entry brought in carries the
 * file's Loan No. (`external_loan_no`) or an as-of date
 * (`imported_arrears_baseline`), and no registration. Those read
 * `csv_import`; everything else stays `application`.
 *
 * A data fix: idempotent (only `application` rows move), no money column is
 * touched, one system audit row with the count when it changes anything, and
 * a dry run that writes nothing.
 */
final class RegistrationSourceBackfill
{
    /** @return int the loans that move (or would move, on a dry run) */
    public function run(bool $dryRun): int
    {
        if ($dryRun) {
            return $this->candidates()->count();
        }

        return DB::transaction(function (): int {
            $ids = $this->candidates()->lockForUpdate()->pluck('id')->all();

            if ($ids === []) {
                return 0;
            }

            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('loans')->whereIn('id', $chunk)->update(['registration_source' => Loan::REGISTRATION_SOURCE_CSV_IMPORT]);
            }

            $count = count($ids);

            AuditLogService::log(
                action: 'loan_registration_source_backfilled',
                newValues: ['loans' => $count, 'registration_source' => Loan::REGISTRATION_SOURCE_CSV_IMPORT],
                description: sprintf(
                    '%d imported %s marked as brought in by the Data Import or Add Existing Loan (system correction)',
                    $count,
                    $count === 1 ? 'loan' : 'loans',
                ),
                asSystem: true,
            );

            return $count;
        });
    }

    /** @return Builder<Loan> */
    private function candidates(): Builder
    {
        return Loan::query()
            ->where('registration_source', Loan::REGISTRATION_SOURCE_APPLICATION)
            ->whereNull('registration_id')
            ->where(fn (Builder $q) => $q->whereNotNull('external_loan_no')->orWhereNotNull('imported_arrears_baseline'));
    }
}
