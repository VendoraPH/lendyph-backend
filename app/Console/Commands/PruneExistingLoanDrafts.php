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
use Throwable;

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
 * Each draft is deleted on its own: one that fails is reported, listed as
 * skipped with the reason, and the run goes on (and exits non-zero). One
 * audit row per run that deleted or skipped something, as a system change,
 * written in a `finally` so every deleted draft is on the record. It names
 * only the drafts' numbers: never the member, the Loan No. or any figure.
 */
#[Signature('existing-loans:prune-drafts
    {--dry-run : Count what would be deleted without touching anything}')]
#[Description('Delete Existing Loans wizard drafts unused for 90 days')]
class PruneExistingLoanDrafts extends Command
{
    public const DAYS = 90;

    /** The reason a draft that failed to delete is listed with; the error itself goes to the log. */
    public const FAILED = 'could not be deleted; it is tried again on the next run';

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
        $skipped = [];
        $failed = false;

        try {
            foreach ($candidates as $id) {
                try {
                    $reason = $this->deleteIfStillStale($id, $cutoff);
                } catch (Throwable $e) {
                    report($e);
                    $failed = true;
                    $reason = self::FAILED;
                }

                if ($reason === null) {
                    $deleted[] = $id;
                } else {
                    $skipped[] = ['draft_id' => $id, 'reason' => $reason];
                }
            }
        } finally {
            $this->audit($deleted, $skipped);
        }

        $this->info('Deleted '.self::count(count($deleted)).' unused for '.self::DAYS.' days.');

        foreach ($skipped as $skip) {
            $this->warn("Skipped draft #{$skip['draft_id']}: {$skip['reason']}.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Deletes the draft under its row lock, or answers why it was left: it is
     * gone, no longer a draft, or was saved again since the run read it.
     */
    private function deleteIfStillStale(int $id, Carbon $cutoff): ?string
    {
        return DB::transaction(function () use ($id, $cutoff): ?string {
            $draft = ExistingLoanRegistration::query()->whereKey($id)->lockForUpdate()->first();

            if ($draft === null) {
                return 'already gone';
            }

            if ($draft->status !== ExistingLoanRegistration::STATUS_DRAFT) {
                return 'no longer a draft';
            }

            if ($draft->updated_at === null || ! $draft->updated_at->lt($cutoff)) {
                return 'saved again since the prune started';
            }

            ExistingLoanAdjustment::query()->where('registration_id', $id)->get()->each->delete();
            $draft->delete();

            return null;
        });
    }

    /**
     * The run's one audit row, written even when a draft failed part-way, so
     * every deleted draft is on the record. Draft numbers and reasons only.
     *
     * @param  list<int>  $deleted
     * @param  list<array{draft_id: int, reason: string}>  $skipped
     */
    private function audit(array $deleted, array $skipped): void
    {
        if ($deleted === [] && $skipped === []) {
            return;
        }

        $description = sprintf(
            'Deleted %s unused for %d days%s.',
            self::count(count($deleted)),
            self::DAYS,
            $deleted === [] ? '' : ' ('.implode(', ', array_map(fn (int $id): string => "draft #{$id}", $deleted)).')',
        );

        if ($skipped !== []) {
            $description .= sprintf(
                ' Skipped %d: %s.',
                count($skipped),
                implode('; ', array_map(fn (array $skip): string => "draft #{$skip['draft_id']} ({$skip['reason']})", $skipped)),
            );
        }

        AuditLogService::log(
            action: 'existing_loan_drafts_pruned',
            newValues: ['deleted' => count($deleted), 'draft_ids' => $deleted, 'skipped' => $skipped, 'unused_days' => self::DAYS],
            description: $description,
            asSystem: true,
        );
    }

    private static function count(int $n): string
    {
        return $n.' existing loan '.($n === 1 ? 'draft' : 'drafts');
    }
}
