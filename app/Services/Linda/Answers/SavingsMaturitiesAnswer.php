<?php

namespace App\Services\Linda\Answers;

use App\Models\SavingsProduct;
use App\Models\TimeDeposit;
use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use App\Services\Savings\Reports\SavingsReports;
use Illuminate\Support\Collection;

/**
 * "Which time deposits are maturing next month?": the Time Deposit Maturities
 * report's own totals and rows (SavingsReports::maturityTotals() and
 * maturitiesQuery()) for the period, in the user's branches or the one named.
 * This month to its last day by default, as the report opens.
 *
 * The report lists every placement maturing in the period (`listed_count`),
 * but its amounts cover only those still owed (`count`), so when the two
 * differ the answer says which one each figure is.
 *
 * It mirrors that report, so it needs `reports:view` and `savings:view`. At
 * most `linda.list_max` placements are listed, each linking to its own page.
 */
final class SavingsMaturitiesAnswer extends Answer
{
    /** A placement's status in the savings screens' words. */
    private const STATUS_WORDS = ['active' => 'Active', 'matured' => 'Matured', 'withdrawn' => 'Withdrawn', 'rolled_over' => 'Rolled over'];

    /** What follows "time deposit" or "time deposits" in a question about them maturing. */
    private const MATURING_WORDS = [
        'maturing', 'are maturing', 'is maturing', 'that are maturing', 'mature', 'matures', 'that mature', 'will mature', 'that will mature',
        'matured', 'that matured', 'have matured', 'maturity', 'maturities',
    ];

    /** Tagalog and Bisaya verbs for maturing, each after "ang", "na" or "nga". */
    private const MATURING_VERBS = [
        'magmature', 'mag mature', 'magmamature', 'magma mature', 'nagmature', 'nag mature', 'nagmamature', 'nagma mature',
        'mamature', 'ma mature', 'momature', 'mo mature', 'mimature', 'mi mature', 'maturing', 'mature', 'matured',
    ];

    /** Question words the matcher doesn't know on their own. */
    private const WHICH = ['alin sa mga', 'aling mga', 'aling', 'unsang mga', 'unsang'];

    public function __construct(private readonly SavingsReports $reports) {}

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::SavingsMaturities,
            module: 'savings',
            permissions: ['savings:view', 'reports:view'],
            subject: 'time deposit maturities',
            promptLine: 'Time deposits maturing in a period, past or still to come: which ones, how many, and the amounts due at maturity. Choose this, never savings_summary, for any question about time deposits maturing. "Which time deposits are maturing next month?", "Aling time deposits ang magma-mature sa susunod na buwan?", "Unsang time deposits ang mo-mature sunod bulan?"',
            period: LindaToolPeriod::ThisMonth,
            phrases: self::phrases(),
            help: 'time deposit maturities',
            takesFuture: true,
        );
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        $period ??= LindaPeriod::named('this_month', true);
        $filters = ['date_from' => $period->from->toDateString(), 'date_to' => $period->to->toDateString(), ...$scope->filters()];
        $totals = $this->reports->maturityTotals($filters);

        if ($totals['listed_count'] === 0 && ! SavingsProduct::query()->exists()) {
            return new LindaReply($this->intent()->value, W::savingsNotSetUp(), 'not_yet', answerFunction: $this->name());
        }

        $max = max(1, (int) config('linda.list_max', 10));
        $rows = $this->reports->maturitiesQuery($filters)->limit($max)->get()
            ->map(fn (TimeDeposit $deposit): array => $this->reports->maturityRow($deposit));

        $blocks = [LindaReply::stats([
            LindaReply::number('Listed', $totals['listed_count']),
            LindaReply::number('Still owed', $totals['count']),
            LindaReply::money('Principal', $totals['total_principal']),
            LindaReply::money('Net Interest', $totals['total_net_interest']),
            LindaReply::money('Due at Maturity', $totals['total_maturity_amount']),
            LindaReply::money('To Pay Out', $totals['payout_amount']),
        ], self::sentence(W::during($period)))];

        if ($rows->isNotEmpty()) {
            $blocks[] = LindaReply::list('Maturing Time Deposits', self::items($rows), true);
        }

        return $this->reply(
            self::inWords($totals, $period, $scope, $max),
            $blocks,
            LindaLinks::forPeriod($user, $period, $scope->branchId, 'savings_maturities'),
            $rows->pluck('borrower_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all(),
        );
    }

    /** @param  array<string, int|string>  $totals */
    private static function inWords(array $totals, LindaPeriod $period, LindaScope $scope, int $max): string
    {
        $listed = (int) $totals['listed_count'];
        $owed = (int) $totals['count'];
        $past = $period->to->lt(LindaPeriod::today());

        if ($listed === 0) {
            return 'No time deposits '.($past ? 'matured ' : 'mature ').W::during($period).' '.W::forScope($scope).'.';
        }

        $amounts = ': '.W::money($totals['total_maturity_amount']).' due at maturity, '.W::money($totals['total_principal']).' principal and '
            .W::money($totals['total_net_interest']).' net interest. To pay out: '.W::money($totals['payout_amount']).'.';

        return self::sentence(W::during($period)).', '.W::count($listed, 'time deposit').' '.($past ? 'matured' : ($listed === 1 ? 'matures' : 'mature')).' '.W::forScope($scope)
            .match (true) {
                $owed === $listed => $amounts,
                $owed === 0 => '. None is still owed: all are already settled.',
                default => '. '.number_format($owed).($owed === 1 ? ' is still owed, and the amounts count only that one' : ' are still owed, and the amounts count only those').$amounts,
            }
        .' '.match (true) {
            $listed > $max => "The first {$max} to mature are listed below; open Time Deposit Maturities for the rest.",
            $listed === 1 => 'It is listed below.',
            default => 'They are listed below, earliest maturity first.',
        };
    }

    /**
     * The report's rows as list rows: the certificate, the member by name and
     * code, the maturity date, amounts and status.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function items(Collection $rows): array
    {
        return $rows->map(fn (array $row): array => [
            'title' => (string) $row['certificate_number'],
            'subtitle' => $row['borrower_name'] === null ? '—' : $row['borrower_name'].' ('.$row['borrower_code'].')',
            'fields' => [
                LindaReply::date('Maturity', $row['maturity_date']),
                LindaReply::money('Principal', $row['principal']),
                LindaReply::money('Due at Maturity', $row['maturity_amount']),
                LindaReply::text('Status', self::STATUS_WORDS[$row['status']] ?? 'Other'),
            ],
            'url' => '/savings/time-deposits/'.$row['id'],
        ])->values()->all();
    }

    /** @return list<string> */
    private static function phrases(): array
    {
        $phrases = ['savings maturities'];

        foreach (['time deposit', 'time deposits'] as $noun) {
            foreach (self::MATURING_WORDS as $words) {
                $phrases[] = "{$noun} {$words}";
            }

            foreach (self::MATURING_VERBS as $verb) {
                foreach (['ang', 'na', 'nga'] as $link) {
                    $phrases[] = "{$noun} {$link} {$verb}";

                    if ($link !== 'ang') {
                        $phrases[] = "{$verb} {$link} {$noun}";

                        continue;
                    }

                    foreach (self::WHICH as $which) {
                        $phrases[] = "{$which} {$noun} {$link} {$verb}";
                    }
                }
            }
        }

        // The matcher owns "maturing time deposits" on its own, so only longer phrases can hold it.
        foreach (['show', 'show me', 'list', 'the', 'our', 'many', 'any'] as $before) {
            $phrases[] = "{$before} maturing time deposits";
        }

        return $phrases;
    }
}
