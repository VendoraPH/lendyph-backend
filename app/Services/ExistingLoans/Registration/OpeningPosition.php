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
 * For a loan released on or before their date, the registration must say
 * whether its balance is already in them: when it is, nothing posts (it would
 * count twice); when it isn't, one journal, Dr loans receivable / Cr 3050,
 * for the principal owed. A loan released after their date can't be in them,
 * so it posts without asking, and "already in them" is refused. Where the books haven't started, the loan's balance
 * belongs in the opening balances the accountant will enter, so nothing
 * posts and nothing is asked.
 */
final class OpeningPosition
{
    public function __construct(private readonly AutomaticPoster $poster) {}

    /**
     * Whether the registration must answer `in_opening_balances`: the books
     * have started, and the loan was released on or before the opening
     * balances' date, so it may already be in them. Without a release date
     * (a draft before step 2), whether the books have started.
     */
    public function answerRequired(?string $releasedOn = null): bool
    {
        $asOf = $this->booksStartedOn();

        return $asOf !== null && ($releasedOn === null || $releasedOn <= $asOf);
    }

    /** The finalised opening balances' date, Y-m-d, or null. */
    public function finalisedAsOf(): ?string
    {
        $journal = $this->finalised();

        return $journal === null ? null : Carbon::parse($journal->date)->toDateString();
    }

    /**
     * Why `$answer` is refused for a loan released on `$releasedOn`, or null:
     * the question is unanswered where it applies, or "already in them" for a
     * loan released after the opening balances' date, which can't be.
     */
    public function refusal(?bool $answer, string $releasedOn): ?string
    {
        $asOf = $this->booksStartedOn();

        if ($asOf === null) {
            return null;
        }

        if ($releasedOn > $asOf) {
            return $answer === true ? sprintf(
                'This loan was released on %s, after the opening balances\' date (%s), so its balance can\'t be in them.',
                RegistrationPlanner::day($releasedOn),
                RegistrationPlanner::day($asOf),
            ) : null;
        }

        return $answer === null ? sprintf(
            'Say whether this loan\'s balance is already in the opening balances (as of %s).',
            RegistrationPlanner::day($asOf),
        ) : null;
    }

    /**
     * Whether the opening-position journal posts: the books have started and
     * the loan isn't in the opening balances, because the user says so or
     * because it was released after their date.
     */
    public function posts(?bool $answer, string $releasedOn): bool
    {
        $asOf = $this->booksStartedOn();

        return $asOf !== null && ($releasedOn > $asOf || $answer === false);
    }

    /** The opening balances' date when the books have started (a chart and finalised opening balances), else null. */
    private function booksStartedOn(): ?string
    {
        return AccountMap::chartExists() ? $this->finalisedAsOf() : null;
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
