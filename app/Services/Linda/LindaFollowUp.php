<?php

namespace App\Services\Linda;

use App\Models\User;
use App\Services\Linda\Answers\LoanApplicationsAnswer;
use App\Services\Linda\Tools\LindaToolRegistry;

/**
 * What a follow-up keeps from the conversation (money review M1), one rule
 * for LindaAssistant and `linda:evaluate`.
 *
 * Only a follow-up keeps anything. It walks back through the earlier
 * questions, newest first, for as long as they were follow-ups themselves,
 * taking a period or branch a follow-up named, and stops at the first
 * question that wasn't one: the question the chain follows. That question's
 * branch is kept, none included, and its period too when it is on the same
 * subject (its this-month default when it named none and the subject has
 * one). An older question never fills in what a newer one left out.
 *
 * Each earlier question is read again by the matcher with the intent of the
 * turn before it; one the matcher can't read ends the walk, keeping the
 * period its words name. The period search also stops at the first earlier
 * question on another subject, so a period never skips a change of subject.
 *
 * With the asking user, a branch is the user's own: the matcher's branch name
 * when it is one of the user's branches, else one of the user's branch names
 * found in the question's words (a question only the model understood, or a
 * "sa ..." phrase the matcher read too much into), else the matcher's name as
 * read, which answers "not among your branches". A branch the user can't see
 * is never looked for.
 *
 * Lookups (a member, a loan or a receipt) are skipped entirely: they carry
 * no period or branch, and the question before one is read with the intent
 * of the turn before it that wasn't a lookup.
 *
 * "How many borrowers does that cover?" always follows the question before it,
 * though it names a topic of its own: its loans and branch are exactly those of
 * the total it follows (self::covered()), or none when they aren't certain.
 *
 * A question with no period whose intent defaults to this month then gets
 * this month, and an intent that takes no period has none.
 */
final class LindaFollowUp
{
    /** The topics whose answer gives the totals of the outstanding and the active loans. */
    private const LOAN_TOTALS = [LindaIntent::LoanSummary, LindaIntent::PortfolioSummary];

    /**
     * The only words a question on a loan total may hold to clearly name no
     * branch, when the matcher can't read it: any other may be a branch.
     */
    private const NAMES_NO_BRANCH = [
        'how', 'much', 'many', 'what', 'whats', 'is', 'are', 'the', 'a', 'of', 'our', 'we', 'us', 'do', 'have', 'as',
        'total', 'overall', 'current', 'currently', 'now', 'today', 'outstanding', 'active', 'unpaid', 'owed', 'remaining',
        'loan', 'loans', 'balance', 'balances', 'amount', 'principal', 'portfolio', 'please', 'show', 'me', 'tell', 'give',
        'for', 'across', 'all', 'branches',
        'magkano', 'ilan', 'ang', 'ng', 'mga', 'natin', 'nating', 'namin', 'kabuuan', 'kabuuang', 'balanse', 'utang', 'lahat', 'po',
        'pila', 'nga', 'nato', 'atong', 'among', 'tanan',
    ];

    /**
     * @param  list<array{question: string, intent: ?string}>  $earlier  oldest first
     * @param  ?string  $choice  the question's own choice; a follow-up without one keeps the earlier one of the same subject
     * @return array{0: ?LindaPeriod, 1: ?string, 2: ?string} the period, the branch and the choice
     */
    public static function carry(LindaIntent $intent, ?LindaPeriod $period, ?string $branchName, bool $followUp, #[\SensitiveParameter] array $earlier, ?User $user = null, ?string $choice = null): array
    {
        $followUp = $followUp || self::asksCovered($intent, $choice);
        $ownBranch = $branchName;
        // With the history full, the oldest question kept may have followed one that wasn't.
        $cut = count($earlier) >= (int) config('linda.limits.history_max');

        if ($followUp) {
            $tool = LindaToolRegistry::tool($intent);
            $choiceOpen = $choice === null && $tool !== null && $tool->choices !== [];
            $earlier = array_values(array_filter($earlier, fn (array $entry): bool => LindaIntent::tryFrom((string) $entry['intent'])?->isLookup() !== true));
            $periodOpen = $period === null;
            $branchOpen = $branchName === null;

            for ($i = count($earlier) - 1; $i >= 0 && ($periodOpen || $branchOpen || $choiceOpen); $i--) {
                $entry = $earlier[$i];
                $sameSubject = $entry['intent'] === $intent->value;
                $before = $i > 0 ? LindaIntent::tryFrom((string) $earlier[$i - 1]['intent']) : null;
                $match = LindaMatcher::match($entry['question'], $before);

                // A change of subject ends the period search: an older
                // question's period never skips over it. Nor does its choice.
                if (! $sameSubject) {
                    $periodOpen = false;
                    $choiceOpen = false;
                }

                if ($choiceOpen) {
                    $choice = $tool->choiceIn(LindaText::clean($entry['question']));
                    $choiceOpen = $choice === null;
                }

                if ($branchOpen && ($found = self::branchOf($match, $entry['question'], $user)) !== null) {
                    $branchName = $found;
                    $branchOpen = false;
                }

                // Dates read for a topic that takes the future are never used on
                // one that doesn't, nor the other way round: the words are read again.
                if ($periodOpen) {
                    $period = $match !== null && $match->intent->takesFuture() === $intent->takesFuture()
                        ? $match->period
                        : LindaPeriod::extract(LindaText::clean($entry['question']), $intent->takesFuture())['period'];
                    $periodOpen = $period === null;
                }

                if ($match === null) {
                    break;
                }

                if (! $match->followUp && ! self::asksCovered($match->intent, $match->choice)) {
                    break;
                }
            }
        }

        if (self::asksCovered($intent, $choice)) {
            [$choice, $branchName] = self::covered($earlier, $ownBranch, $user, $cut);
        } elseif ($intent === LindaIntent::LoanApplications) {
            // Said here, so that no choice is left to mean only "which loans?".
            $choice ??= LoanApplicationsAnswer::FOR_APPROVAL;
        }

        if (! $intent->takesPeriod()) {
            return [null, $branchName, $choice];
        }

        if ($period === null && $intent->defaultsToThisMonth()) {
            $period = LindaPeriod::named('this_month', $intent->takesFuture());
        }

        return [$period, $branchName, $choice];
    }

    /** Whether a question asks how many borrowers the total before it covers. */
    private static function asksCovered(LindaIntent $intent, ?string $choice): bool
    {
        return $intent === LindaIntent::LoanApplications && $choice === LoanApplicationsAnswer::BORROWERS;
    }

    /**
     * The loans "that" stands for: the choice of LoanApplicationsAnswer (a
     * status, or BORROWERS for the loan totals) and the branch of the total it
     * follows. Never a wider or another set of loans: no choice, which the
     * answer asks about, when there is no loan total before it or its branch
     * isn't certain.
     *
     * @param  list<array{question: string, intent: ?string}>  $earlier  oldest first, without lookups
     * @param  ?string  $branchName  the branch the question itself names, kept over the total's
     * @return array{0: ?string, 1: ?string}
     */
    private static function covered(#[\SensitiveParameter] array $earlier, ?string $branchName, ?User $user, bool $cut): array
    {
        for ($i = count($earlier) - 1; $i >= 0; $i--) {
            $topic = self::topicAt($earlier, $i);
            $match = self::read($earlier, $i);
            $branchName ??= $match?->branchName;

            if (in_array($topic, self::LOAN_TOTALS, true)) {
                $choice = LoanApplicationsAnswer::BORROWERS;
            } elseif ($topic !== LindaIntent::LoanApplications || $match === null) {
                break;
            } elseif ($match->choice === LoanApplicationsAnswer::BORROWERS || ($match->choice === null && $match->followUp && ($i === 0 || self::topicAt($earlier, $i - 1) === $topic))) {
                // Another "that", or only a new branch: the total is further back.
                continue;
            } else {
                $choice = $match->choice ?? LoanApplicationsAnswer::FOR_APPROVAL;
            }

            $branchName ??= match (true) {
                $match === null => self::branchOfUnread($earlier, $i, $user, $cut),
                $match->followUp => self::kept(array_slice($earlier, 0, $i), $user, $cut),
                default => null,
            };

            return $branchName === false ? [null, null] : [$choice, $branchName];
        }

        return [null, null];
    }

    /**
     * The branch of a loan total only the model could read: one visible branch
     * found in its words, or none when its words clearly name none. It may
     * then stand alone or follow the question before it, so that one must have
     * no branch to keep. False when it isn't certain.
     *
     * @param  list<array{question: string, intent: ?string}>  $earlier
     */
    private static function branchOfUnread(#[\SensitiveParameter] array $earlier, int $i, ?User $user, bool $cut): string|false|null
    {
        $question = $earlier[$i]['question'];
        $found = self::branchOf(null, $question, $user);

        if ($found !== null) {
            return $found;
        }

        $alone = $i === 0 ? ! $cut : self::kept(array_slice($earlier, 0, $i), $user, $cut) === null;

        return $alone && array_diff(LindaText::words(LindaText::clean($question)), self::NAMES_NO_BRANCH) === [] ? null : false;
    }

    /**
     * The branch a follow-up after $earlier keeps, by carry()'s own walk: null
     * for none, false when the question it follows is no longer kept.
     *
     * @param  list<array{question: string, intent: ?string}>  $earlier
     */
    private static function kept(#[\SensitiveParameter] array $earlier, ?User $user, bool $cut): string|false|null
    {
        for ($i = count($earlier) - 1; $i >= 0; $i--) {
            $match = self::read($earlier, $i);
            $found = self::branchOf($match, $earlier[$i]['question'], $user);

            if ($found !== null) {
                return $found;
            }

            // The first question of a conversation follows nothing, unless its words say so.
            if ($match === null || (! $match->followUp && ! (self::asksCovered($match->intent, $match->choice) && ($i > 0 || $cut)))) {
                return null;
            }
        }

        return false;
    }

    /**
     * An earlier question as the matcher reads it. The oldest is read as if
     * one on its own topic came before, so its words still show a follow-up.
     *
     * @param  list<array{question: string, intent: ?string}>  $earlier
     */
    private static function read(#[\SensitiveParameter] array $earlier, int $i): ?LindaMatch
    {
        return LindaMatcher::match($earlier[$i]['question'], self::topicAt($earlier, max($i - 1, 0)));
    }

    /** @param  list<array{question: string, intent: ?string}>  $earlier */
    private static function topicAt(#[\SensitiveParameter] array $earlier, int $i): ?LindaIntent
    {
        return LindaIntent::tryFrom((string) $earlier[$i]['intent']);
    }

    /** The branch an earlier question names, by the rule in the class comment. */
    private static function branchOf(?LindaMatch $match, #[\SensitiveParameter] string $question, ?User $user): ?string
    {
        $named = $match?->branchName;

        if ($user === null) {
            return $named;
        }

        if ($named !== null && LindaScope::resolve($user, $named)->ok()) {
            return $named;
        }

        // The matcher read the whole question and found no branch: it had none.
        if ($match !== null && $named === null) {
            return null;
        }

        return LindaScope::visibleBranchIn($user, $question) ?? $named;
    }
}
