<?php

namespace App\Console\Commands;

use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use App\Services\AuditLogService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Retention for the Existing Loans wizard's drafts (plan §2.2): a draft no one
 * has saved for 90 days is deleted with its reconciliation adjustments, daily
 * at 03:50 Manila. A draft is never a loan, so nothing else refers to it; the
 * member's documents its adjustments pointed at stay on the member.
 *
 * Registered, discarded and voided registrations are records and are never
 * touched. Each draft is deleted under its own row lock, after reading its
 * status and last save again, so a draft saved while the prune runs stays.
 *
 * One audit row per run that deleted something, as a system change, naming
 * only the drafts' numbers: never the member, the Loan No. or any figure.
 */
#[Signature('existing-loans:prune-drafts
    {--dry-run : Count what would be deleted without touching anything}')]
#[Description('Delete Existing Loans wizard drafts unused for 90 days')]
class PruneExistingLoanDrafts extends Command
{
    public const DAYS = 90;

    public function handle(): int
    {
        $cutoff = Carbon::now()->subDays(self::DAYS);
        $candidates = ExistingLoanRegistration::query()
            ->where('status', ExistingLoanRegistration::STATUS_DRAFT)
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($this->option('dry-run')) {
            $this->info('Would delete '.self::count(count($candidates)).' unused for '.self::DAYS.' days.');

            return self::SUCCESS;
        }

        $deleted = [];

        foreach ($candidates as $id) {
            if ($this->deleteIfStillStale($id, $cutoff)) {
                $deleted[] = $id;
            }
        }

        if ($deleted !== []) {
            AuditLogService::log(
                action: 'existing_loan_drafts_pruned',
                newValues: ['deleted' => count($deleted), 'draft_ids' => $deleted, 'unused_days' => self::DAYS],
                description: sprintf(
                    'Deleted %s unused for %d days (%s).',
                    self::count(count($deleted)),
                    self::DAYS,
                    implode(', ', array_map(fn (int $id): string => "draft #{$id}", $deleted)),
                ),
                asSystem: true,
            );
        }

        $this->info('Deleted '.self::count(count($deleted)).' unused for '.self::DAYS.' days.');

        return self::SUCCESS;
    }

    private function deleteIfStillStale(int $id, Carbon $cutoff): bool
    {
        return DB::transaction(function () use ($id, $cutoff): bool {
            $draft = ExistingLoanRegistration::query()->whereKey($id)->lockForUpdate()->first();

            if ($draft === null || $draft->status !== ExistingLoanRegistration::STATUS_DRAFT || $draft->updated_at === null || ! $draft->updated_at->lt($cutoff)) {
                return false;
            }

            ExistingLoanAdjustment::query()->where('registration_id', $id)->get()->each->delete();
            $draft->delete();

            return true;
        });
    }

    private static function count(int $n): string
    {
        return $n.' existing loan '.($n === 1 ? 'draft' : 'drafts');
    }
}
