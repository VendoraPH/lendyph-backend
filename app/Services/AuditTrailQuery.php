<?php

namespace App\Services;

use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Audit Trail's entries for a set of filters: the one query its list, its
 * CSV export (AuditLogController) and Linda's loan setting changes read, so
 * they can never disagree. It checks no permission: every caller needs
 * `branches:view_all` with its own audit permission first.
 */
final class AuditTrailQuery
{
    /**
     * Every filter is gated on filled() — PRESENCE — rather than on truthiness.
     * `Builder::when()` skips its callback for any falsy condition, and `0` and
     * `'0'` are falsy, so `?user_id=0` dropped the scoping filter and returned
     * the entire audit trail — every actor's activity, with `old_values` and
     * `new_values` payloads — to a caller who had asked about one user. Same
     * hole, same fix, as the loan, collateral, repayment, share-capital and user
     * lists. It bit the CSV export too, which shares this builder.
     *
     * @param  array<string, mixed>  $filters  search, user_id, branch_id, action, auditable_type, module, date_from, date_to
     */
    public static function for(array $filters): Builder
    {
        $search = $filters['search'] ?? null;
        $userId = $filters['user_id'] ?? null;
        $branchId = $filters['branch_id'] ?? null;
        $action = $filters['action'] ?? null;
        $auditableType = $filters['auditable_type'] ?? null;
        $module = $filters['module'] ?? null;
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;

        return AuditLog::with('user', 'auditable', 'portalUser.borrower', 'branch:id,name')
            ->when(filled($search), function ($q) use ($search) {
                $like = LikePattern::contains($search);

                $q->where(function ($q) use ($like) {
                    $q->where('action', 'like', $like)
                        ->orWhere('auditable_type', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhereHas('user', function ($uq) use ($like) {
                            $uq->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhere('username', 'like', $like);
                        });
                });
            })
            ->when(filled($userId), fn ($q) => $q->where('user_id', $userId))
            ->when(filled($branchId), fn ($q) => $q->where('branch_id', $branchId))
            ->when(filled($action), fn ($q) => $q->where('action', $action))
            ->when(filled($auditableType), fn ($q) => $q->where('auditable_type', 'like', LikePattern::contains($auditableType)))
            ->when(filled($module), fn ($q) => AuditLogModules::constrain($q, $module))
            ->when(filled($dateFrom), fn ($q) => $q->where('created_at', '>=', self::manilaDayStart($dateFrom)))
            ->when(filled($dateTo), fn ($q) => $q->where('created_at', '<', self::manilaDayStart($dateTo)->addDay()));
    }

    /**
     * The first instant of a calendar day in the app timezone (Asia/Manila).
     *
     * `created_at` holds the Manila wall clock (AuditLog stamps it from PHP's
     * clock), and a Carbon binding is written as its own wall clock, so the
     * filter covers exactly the Manila days picked: from the start day's
     * 00:00:00 up to, but not including, the day after the end day.
     */
    private static function manilaDayStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, config('app.timezone'));
    }
}
