<?php

namespace App\Services\Cda;

use App\Models\CdaReport;
use App\Models\CdaSetting;
use App\Services\AuditLogService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The mediation and conciliation report is due 15 days after each half, not
 * 30 (owner pack research, 2026-11-29): CDA MC No. 2013-20 §15 ("within
 * fifteen (15) days after the end of every semester") and the Revised IRR of
 * RA 9520, Rule 7 §4.3.3(d). H1 is due July 15 and H2 January 15.
 *
 * One correction, run by the migration on deploy and by `php artisan
 * cda:mediation-deadline --dry-run` to preview it:
 *
 * - the setting moves from the old default, 30, to 15. A value staff chose
 *   themselves (anything but 30) is left as it is and listed;
 * - each mediation report not yet finalized or submitted (draft, for approval
 *   or approved) whose default due date is still the old rule's (the half's
 *   end + 30) moves to the half's end + 15. A report already finalized,
 *   submitted, accepted or returned for correction keeps its date, and so
 *   does a staff override (it is read before the default anyway).
 *
 * Each change is re-read under its row's lock and writes one audit row as a
 * system change. A second run changes nothing.
 */
final class MediationDeadlineCorrection
{
    public const OLD_DAYS = 30;

    public const NEW_DAYS = 15;

    /** The report states whose deadline still moves. */
    public const OPEN_STATUSES = [CdaReport::STATUS_DRAFT, CdaReport::STATUS_FOR_REVIEW, CdaReport::STATUS_APPROVED];

    /**
     * @return array{setting: array{from: int, to: int, changed: bool, reason: ?string}, moved: list<array{report_id: int, year: int, part: string, from: string, to: string}>, kept: list<array{report_id: int, reason: string}>}
     */
    public function run(bool $dryRun): array
    {
        $setting = $this->setting($dryRun);
        $moved = [];
        $kept = [];

        $reports = CdaReport::query()
            ->with('period:id,year')
            ->where('report_type', 'mediation')
            ->orderBy('id')
            ->get();

        foreach ($reports as $report) {
            $year = (int) $report->period->year;
            $old = self::due($year, $report->part, self::OLD_DAYS);
            $new = self::due($year, $report->part, self::NEW_DAYS);

            if (! in_array($report->status, self::OPEN_STATUSES, true)) {
                if ($report->default_due_on?->toDateString() === $old) {
                    $kept[] = ['report_id' => $report->id, 'reason' => "already {$report->status}"];
                }

                continue;
            }

            if ($report->default_due_on?->toDateString() !== $old) {
                continue;
            }

            if (! $dryRun && ! $this->move($report->id, $old, $new)) {
                $kept[] = ['report_id' => $report->id, 'reason' => 'changed while this ran'];

                continue;
            }

            $moved[] = ['report_id' => $report->id, 'year' => $year, 'part' => $report->part, 'from' => $old, 'to' => $new];
        }

        return ['setting' => $setting, 'moved' => $moved, 'kept' => $kept];
    }

    /** The half's end plus $days: H1 from June 30, H2 from December 31. */
    public static function due(int $year, string $part, int $days): string
    {
        $end = $part === ReportTypes::H1
            ? CarbonImmutable::create($year, 6, 30, 0, 0, 0, Deadlines::TIMEZONE)
            : CarbonImmutable::create($year, 12, 31, 0, 0, 0, Deadlines::TIMEZONE);

        return $end->addDays($days)->toDateString();
    }

    /** @return array{from: int, to: int, changed: bool, reason: ?string} */
    private function setting(bool $dryRun): array
    {
        $current = (int) CdaSetting::current()->mediation_deadline_days;

        if ($current !== self::OLD_DAYS) {
            return ['from' => $current, 'to' => $current, 'changed' => false, 'reason' => $current === self::NEW_DAYS ? null : 'a value staff chose'];
        }

        if ($dryRun) {
            return ['from' => self::OLD_DAYS, 'to' => self::NEW_DAYS, 'changed' => true, 'reason' => null];
        }

        $changed = DB::transaction(function (): bool {
            $row = CdaSetting::query()->orderBy('id')->lockForUpdate()->firstOrFail();

            if ((int) $row->mediation_deadline_days !== self::OLD_DAYS) {
                return false;
            }

            CdaSetting::query()->whereKey($row->id)->update(['mediation_deadline_days' => self::NEW_DAYS]);
            AuditLogService::log(
                'updated',
                $row,
                ['mediation_deadline_days' => self::OLD_DAYS],
                ['mediation_deadline_days' => self::NEW_DAYS],
                'Mediation reports are due 15 days after each half (CDA MC No. 2013-20 §15): system correction',
                asSystem: true,
            );

            return true;
        });

        return ['from' => self::OLD_DAYS, 'to' => self::NEW_DAYS, 'changed' => $changed, 'reason' => $changed ? null : 'changed while this ran'];
    }

    private function move(int $reportId, string $old, string $new): bool
    {
        return DB::transaction(function () use ($reportId, $old, $new): bool {
            /** @var CdaReport $locked */
            $locked = CdaReport::query()->whereKey($reportId)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, self::OPEN_STATUSES, true) || $locked->default_due_on?->toDateString() !== $old) {
                return false;
            }

            CdaReport::query()->whereKey($reportId)->update(['default_due_on' => $new]);
            AuditLogService::log(
                'updated',
                $locked,
                ['default_due_on' => $old],
                ['default_due_on' => $new],
                "CDA mediation report deadline moved from {$old} to {$new} (15 days after the half, MC No. 2013-20 §15): system correction",
                asSystem: true,
            );

            return true;
        });
    }
}
