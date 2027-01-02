<?php

namespace App\Services\Linda\Answers;

use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\ShareCapitalMemberService;

/**
 * "How much share capital do we have?": the share capital member list's
 * `meta.totals` (GET /share-capital/members, ShareCapitalMemberService::
 * bookTotals()) as of today: the balance, what was paid in (credits) and
 * taken out (debits), and how many members hold share capital, in the
 * caller's branches or the one named. It needs `share_capital:view`, as the
 * list does. Never a member's name or code. A branch figure is each member's
 * whole balance in the branch they are in now, and says so.
 */
final class ShareCapitalSummaryAnswer extends Answer
{
    public function __construct(private readonly ShareCapitalMemberService $members) {}

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::ShareCapitalSummary,
            module: 'share_capital',
            permissions: ['share_capital:view'],
            subject: 'share capital figures',
            promptLine: 'Members\' share capital (capital build-up, CBU) as of now: the balance, what was paid in and taken out, and how many members hold it. "How much share capital do we have?", "Magkano ang share capital natin?", "Pila ang kapital sa mga miyembro?"',
            inOpenQuestions: true,
        );
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        $totals = $this->members->bookTotals($scope->branchId === null ? $scope->branchIds : [$scope->branchId]);
        $count = (int) $totals['member_count'];

        // The member list counts each member's whole balance in the branch
        // they are in now, not the branch each entry posted in (Phase 6
        // MB-BE3), so a branch figure says so. Organisation-wide, the two agree.
        $figure = $scope->branchId === null && $scope->branchIds === null
            ? 'share capital '.W::forScope($scope)
            : 'share capital held by members now in '.$scope->label;

        $answer = $count === 0
            ? W::asOfToday().', no member holds share capital '.W::forScope($scope).'.'
            : W::asOfToday().', '.$figure.' is '.W::money($totals['balance']).', held by '
                .W::count($count, 'member').' ('.W::money($totals['total_credits']).' paid in, '
                .W::money($totals['total_debits']).' taken out).';

        if ($period !== null) {
            $answer .= ' '.W::todayOnly();
        }

        return $this->reply($answer, [
            LindaReply::stats([
                LindaReply::money('Share Capital Balance', $totals['balance']),
                LindaReply::number('Members With Share Capital', $count),
                LindaReply::money('Total Credits', $totals['total_credits']),
                LindaReply::money('Total Debits', $totals['total_debits']),
            ], W::asOfToday()),
        ], LindaLinks::for($user, 'share_capital'));
    }
}
