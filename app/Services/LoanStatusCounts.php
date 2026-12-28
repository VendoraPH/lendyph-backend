<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many loans are in each status, for the Loans screen's cards and tabs
 * (GET /loans `meta.stats`) and for Linda, so both state the same figures.
 *
 * Counted over the branches the viewer may see (BranchAccess), narrowed only by
 * a branch and a borrower: never by a search, status, product or date, because
 * a tab scoped to the active filter would only repeat the size of the page
 * already on screen.
 */
class LoanStatusCounts
{
    /**
     * @return array{draft: int, for_review: int, approved: int, rejected: int, released: int, ongoing: int, completed: int, defaulted: int, restructured: int, void: int, active: int, past_due: int, current: int}
     */
    public function for(User $viewer, ?int $branchId = null, ?int $borrowerId = null): array
    {
        $loans = $this->loans($viewer, $branchId, $borrowerId);

        $counts = (clone $loans)
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->toArray();

        $of = fn (string $status): int => (int) ($counts[$status] ?? 0);

        return [
            'draft' => $of('draft'),
            'for_review' => $of('for_review'),
            'approved' => $of('approved'),
            'rejected' => $of('rejected'),
            'released' => $of('released'),
            'ongoing' => $of('ongoing'),
            'completed' => $of('completed'),
            'defaulted' => $of('defaulted'),
            // Loans closed because their balance moved to a restructure: left
            // out, they would vanish from the screen's tab counts.
            'restructured' => $of('restructured'),
            'void' => $of('void'),
            // The Active Loans card: summed from the constant `status=active`
            // filters on, so the card and the tab it opens can't disagree.
            'active' => array_sum(array_map($of, Loan::ACTIVE_STATUSES)),
            // Not a status but a property of the loan's schedule, so it can't
            // come out of the GROUP BY: it overlaps `released`, `ongoing` and
            // `defaulted`. Counted by the scope `status=past_due` filters on.
            'past_due' => (clone $loans)->pastDue()->count(),
            // Not a status either: the active loans that are not past due, by
            // the scope `status=current` filters on.
            'current' => (clone $loans)->current()->count(),
        ];
    }

    /**
     * How many people hold the loans in $statuses, each counted once however
     * many of the loans are theirs, over the same loans self::for() counts.
     *
     * @param  list<string>  $statuses
     */
    public function borrowers(User $viewer, array $statuses, ?int $branchId = null): int
    {
        return $this->loans($viewer, $branchId)
            ->whereIn('loans.status', $statuses)
            ->distinct()
            ->count('loans.borrower_id');
    }

    /** @return Builder<Loan> */
    private function loans(User $viewer, ?int $branchId, ?int $borrowerId = null): Builder
    {
        return Loan::visibleTo($viewer)
            ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
            ->when($borrowerId !== null, fn ($query) => $query->where('loans.borrower_id', $borrowerId));
    }
}
