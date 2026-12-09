<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\AccountingJournal;
use App\Models\Loan;
use App\Models\User;
use App\Services\Accounting\AccountMap;
use App\Services\Accounting\AutomaticPoster;
use App\Services\Accounting\OpeningBalancePoster;
use Illuminate\Support\Carbon;

/**
 * A registered existing loan's opening position in the books (plan §3.5, D4).
 *
 * Posted only where the books have started: a chart of accounts exists and
 * the opening balances are finalised (a posted `opening_balance` journal).
 * Then the registration must say whether the loan's balance is already in
 * those opening balances: when it is, nothing posts (it would count twice);
 * when it isn't, one journal, Dr loans receivable / Cr 3050, for the
 * principal owed. Where the books haven't started, the loan's balance
 * belongs in the opening balances the accountant will enter, so nothing
 * posts and nothing is asked.
 */
final class OpeningPosition
{
    public function __construct(private readonly AutomaticPoster $poster) {}

    /** Whether the registration must answer `in_opening_balances`. */
    public function answerRequired(): bool
    {
        return AccountMap::chartExists() && $this->finalised() !== null;
    }

    /** The finalised opening balances' date, Y-m-d, or null. */
    public function finalisedAsOf(): ?string
    {
        $journal = $this->finalised();

        return $journal === null ? null : Carbon::parse($journal->date)->toDateString();
    }

    public function post(Loan $loan, int $principalCentavos, string $releasedOn, User $user): ?AccountingJournal
    {
        return $this->poster->existingLoanOpening($loan, $principalCentavos, $releasedOn, $user->id);
    }

    private function finalised(): ?AccountingJournal
    {
        return AccountingJournal::query()
            ->where('source', OpeningBalancePoster::SOURCE)
            ->where('status', 'posted')
            ->orderBy('id')
            ->first(['id', 'date']);
    }
}
