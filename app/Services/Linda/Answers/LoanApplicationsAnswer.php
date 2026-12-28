<?php

namespace App\Services\Linda\Answers;

use App\Models\Loan;
use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use App\Services\LoanStatusCounts;

/**
 * "How many loan applications are waiting for approval?": the Loans screen's
 * own counts by status (LoanStatusCounts, GET /loans `meta.stats`), as of
 * today, with the borrowers behind them. "Waiting for approval" is the
 * screen's For Approval tab (`for_review`), whoever approves next; the loans
 * waiting on the asker's own role are the menu badge's figure, not this one.
 *
 * It also answers "How many borrowers does that cover?" after a loan total:
 * LindaFollowUp finds the total, and people are counted once over exactly its
 * loans. It leaves no choice when it can't be sure which total that is, and
 * the answer then asks.
 */
final class LoanApplicationsAnswer extends Answer
{
    /** The borrowers of the total "that" names: here, the loan summary's Outstanding and Active Loans. */
    public const BORROWERS = 'borrowers';

    public const FOR_APPROVAL = 'for_approval';

    /** Each status a question may ask for: the stored status, the screen's label, then its words for one and for many. */
    private const STATUSES = [
        self::FOR_APPROVAL => ['for_review', 'For Approval', 'is waiting for approval', 'are waiting for approval'],
        'draft' => ['draft', 'Draft', 'is still in draft', 'are still in draft'],
        'approved' => ['approved', 'Approved', 'is approved and not yet released', 'are approved and not yet released'],
        'rejected' => ['rejected', 'Rejected', 'is rejected', 'are rejected'],
    ];

    /** "How many borrowers does that cover?", in cleaned text. */
    private const COVERS = [
        'borrowers does that cover', 'borrowers does it cover', 'borrowers does this cover',
        'members does that cover', 'members does it cover', 'members does this cover',
        'borrowers ang sakop niyan', 'members ang sakop niyan', 'miyembro ang sakop niyan',
        'borrowers ang sakop ana', 'members ang sakop ana', 'miyembro ang sakop ana',
    ];

    /** Words that ask for the applications that came in, which the screen has no count of. */
    private const ASKS_RECEIVED = '/(?<![\pL\pN])(did we get|did we receive|received|submitted|natanggap|nadawat)(?![\pL\pN])/u';

    public function __construct(private readonly LoanStatusCounts $counts) {}

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::LoanApplications,
            module: 'loans',
            permissions: ['loans:view'],
            subject: 'loan application figures',
            promptLine: 'Loan applications by status (waiting for approval, draft, approved, rejected), as of now; and how many borrowers an earlier loan total covers (choice borrowers, a follow-up). "How many loan applications are waiting for approval?", "How many borrowers does that cover?", "Ilan ang loans na naghihintay ng approval?", "Pila ka loan applications ang naghulat og approval?"',
            period: LindaToolPeriod::Optional,
            phrases: [
                'loan applications', 'loan application', 'loan applications by status', 'pending loans', 'loans for approval',
                'loans are for approval', 'loans for review', 'loans waiting for approval', 'loans are waiting for approval',
                'loans awaiting approval', 'loans are awaiting approval', 'loans pending approval', 'loans are pending approval',
                'draft loans', 'approved loans', 'rejected loans',
                'loans na naghihintay ng approval', 'loans ang naghihintay ng approval',
                // The matcher owns "pila ka loan", so the longer phrase says these are applications.
                'pila ka loan applications', 'pila ka loan application',
                'loans nga naghulat og approval', 'loans ang naghulat og approval', 'loans ang naghulat ug approval',
                ...self::COVERS,
            ],
            help: 'loan applications',
            choices: [
                self::FOR_APPROVAL => [
                    'approval', 'waiting', 'waiting for approval', 'awaiting', 'pending', 'for review',
                    'naghihintay', 'naghihintay ng approval', 'naghulat', 'naghulat og approval', 'naghulat ug approval',
                ],
                'draft' => ['draft', 'drafts'],
                'approved' => ['approved', 'aprubado'],
                'rejected' => ['rejected', 'tinanggihan'],
                self::BORROWERS => self::COVERS,
            ],
        );
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        if ($this->choice === null) {
            return new LindaReply(
                $this->intent()->value,
                'Which loans do you mean? I can count the members behind the outstanding and active loans, or behind the loan applications of one status. '
                    .'First ask "How many active loans do we have?" or "How many loan applications are waiting for approval?", with the full branch name if you want one branch, then ask how many members that covers.',
                'not_yet',
                answerFunction: $this->name(),
            );
        }

        $dated = $period !== null && $period->key !== 'today';

        if ($this->choice === self::BORROWERS) {
            return $this->membersWithLoans($user, $scope, $dated);
        }

        return $this->applications($user, $scope, $this->choice, $dated || preg_match(self::ASKS_RECEIVED, mb_strtolower((string) $question)) === 1);
    }

    private function applications(User $user, LindaScope $scope, string $asked, bool $received): LindaReply
    {
        $counts = $this->counts->for($user, $scope->branchId);
        [$status, , $one, $many] = self::STATUSES[$asked];
        $count = $counts[$status];

        if ($count === 0) {
            $answer = "No loan applications {$many} ".W::forScope($scope).' as of today, '.W::today().'.';
        } else {
            $answer = W::asOfToday().', '.W::count($count, 'loan application').' from '
                .W::count($this->counts->borrowers($user, [$status], $scope->branchId), 'member')
                .' '.($count === 1 ? $one : $many).' '.W::forScope($scope).'.';

            if ($asked === self::FOR_APPROVAL) {
                $answer .= ' This is every loan under For Approval on the Loans screen, whoever approves it next.';
            }
        }

        // Said first, so today's count is never read as the count of a period.
        if ($received) {
            $answer = 'I can\'t count the loan applications received in a period, only where they stand today. '.$answer;
        }

        $items = array_map(
            fn (array $row): array => LindaReply::number($row[1], $counts[$row[0]]),
            array_values(self::STATUSES),
        );

        return $this->reply($answer, [LindaReply::stats($items, W::asOfToday())], LindaLinks::for($user, 'loans_'.$asked));
    }

    /**
     * The loan summary and the portfolio give Outstanding over collectible
     * loans and Active Loans over the active ones, side by side, so the people
     * behind each are given apart rather than one of them being guessed.
     */
    private function membersWithLoans(User $user, LindaScope $scope, bool $dated): LindaReply
    {
        $outstanding = $this->counts->borrowers($user, Loan::COLLECTIBLE_STATUSES, $scope->branchId);
        $active = $this->counts->borrowers($user, Loan::ACTIVE_STATUSES, $scope->branchId);
        $covered = W::asOfToday().', the outstanding amount covers '.W::count($outstanding, 'member');

        $answer = match (true) {
            $outstanding === 0 => 'No members have outstanding or active loans '.W::forScope($scope).' as of today, '.W::today().'.',
            $active === 0 => $covered.' '.W::forScope($scope).', all with defaulted loans. There are no active loans. Each member is counted once.',
            default => $covered.' and the active loans cover '.number_format($active).' '.W::forScope($scope)
                .'. Each member is counted once. Outstanding includes defaulted loans.',
        };

        return $this->reply($dated ? $answer.' '.W::todayOnly() : $answer, [LindaReply::stats([
            LindaReply::number('Members With Outstanding Loans', $outstanding),
            LindaReply::number('Members With Active Loans', $active),
        ], W::asOfToday())], LindaLinks::for($user, 'active_loans'));
    }
}
