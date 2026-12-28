<?php

namespace App\Services\Linda\Answers;

use App\Models\Loan;
use App\Models\Repayment;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPayments;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaWording as W;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Payment History's Total Collected for the period (LindaPayments), whole, by
 * date or by payment method, this month by default; or who recorded the
 * latest payment on that page, which lists voided payments too.
 */
final class PaymentBreakdownAnswer extends Answer
{
    private const BY_DATE = [
        'by date', 'by payment date', 'by day', 'per date', 'per day', 'daily',
        'kada petsa', 'bawat petsa', 'kada araw', 'bawat araw', 'matag petsa', 'matag adlaw', 'kada adlaw',
    ];

    private const BY_METHOD = [
        'by method', 'by payment method', 'per method', 'per payment method', 'by mode of payment',
        'kada paraan', 'bawat paraan', 'kada method', 'matag paagi', 'kada paagi', 'matag method',
    ];

    private const LATEST = [
        'most recent payment', 'latest payment', 'last payment',
        'pinakabagong bayad', 'huling bayad', 'pinakabag ong bayad', 'katapusang bayad',
    ];

    public function __construct(private readonly LindaPayments $payments) {}

    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::PaymentBreakdown,
            module: 'payments',
            permissions: ['payments:view'],
            subject: 'payment history figures',
            promptLine: 'The total collected split by date or by payment method (choice date or method; none when the question asks for the total with no split named), and who recorded or encoded the most recent payment (choice latest). It comes before collection_details for a split by date or by method. "Collections by method this month", "Pila ang total collections matag petsa?", "Who recorded the most recent payment?"',
            period: LindaToolPeriod::Optional,
            phrases: self::phrases(),
            help: 'collections by date or method',
            choices: ['date' => self::BY_DATE, 'method' => self::BY_METHOD, 'latest' => self::LATEST],
        );
    }

    /** @return list<string> */
    private static function phrases(): array
    {
        $phrases = [
            'pila ang total collections', 'pila ang total collection', 'pila ang total nga koleksyon',
            'magkano ang total collections', 'magkano ang total collection', 'magkano ang kabuuang koleksyon',
            'breakdown of collections', 'collections breakdown', 'breakdown sa koleksyon', 'breakdown ng koleksyon',
        ];

        foreach (['collections', 'collection', 'koleksyon', 'payments'] as $noun) {
            foreach ([...self::BY_DATE, ...self::BY_METHOD] as $split) {
                array_push($phrases, "{$noun} {$split}", "breakdown of {$noun} {$split}");
            }
        }

        foreach (['recorded the', 'encoded the', 'nag record ng', 'nagrecord ng', 'nag encode ng', 'nag record sa', 'nagrecord sa', 'nag encode sa'] as $recorded) {
            foreach (self::LATEST as $latest) {
                $phrases[] = "{$recorded} {$latest}";
            }
        }

        return $phrases;
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        return $this->choice === 'latest'
            ? $this->latest($user, $scope, $period)
            : $this->total($user, $scope, $period ?? LindaPeriod::named('this_month'));
    }

    private function total(User $user, LindaScope $scope, LindaPeriod $period): LindaReply
    {
        $figures = $this->payments->summary($scope->branchIds, $scope->branchId, $period, null, 1);
        $total = Money::toCentavos($figures['total']);
        [$split, $parts, $insurance] = $this->parts($scope, $period);

        // A payment saved between the two reads: no figure rather than parts that don't add up.
        if (array_sum(array_column($parts, 'centavos')) !== $total || array_sum(array_column($parts, 'count')) !== $figures['count']) {
            throw new RuntimeException('The parts of the collections do not add up to their total.');
        }

        $links = LindaLinks::forPeriod($user, $period, $scope->branchId, 'payment_history', 'repayments_list');

        if ($figures['count'] === 0) {
            return $this->reply('No payments were recorded '.W::during($period).' '.W::forScope($scope).'.', [], $links);
        }

        $stats = [LindaReply::number('Payments', $figures['count']), LindaReply::money('Total Collected', $figures['total'])];
        $answer = W::centavos($total).' was collected '.W::during($period).' '.W::forScope($scope).', from '.W::count($figures['count'], 'payment').'. ';

        if ($insurance > 0) {
            $stats[] = LindaReply::money('Insurance Premium Collected', $insurance / 100);
            $answer .= 'It includes '.W::centavos($insurance).' of insurance premium, which the Daily Collection Report leaves out. ';
        }

        $blocks = [LindaReply::stats($stats, self::sentence(W::during($period)))];

        if ($this->choice === null) {
            return $this->reply($answer.'Would you like to see it by date or by method?', $blocks, $links);
        }

        $blocks[] = LindaReply::list('Collected by '.$split, array_map(fn (array $part): array => [
            'title' => $part['title'],
            'fields' => [LindaReply::money('Amount', $part['centavos'] / 100), LindaReply::number('Payments', $part['count'])],
        ], $parts));

        return $this->reply($answer."It is split by {$split} below.", $blocks, $links);
    }

    /**
     * The posted payments summed in SQL by method, or by date: by day up to a
     * month, by month up to a year, then by year, so every part is listed.
     *
     * @return array{string, list<array{title: string, centavos: int, count: int}>, int} the split's name, its parts, and the insurance premium within them in centavos
     */
    private function parts(LindaScope $scope, LindaPeriod $period): array
    {
        $days = (int) $period->from->startOfDay()->diffInDays($period->to->startOfDay()) + 1;
        [$split, $column] = match (true) {
            $this->choice !== 'date' => ['method', 'method'],
            $days <= 31 => ['date', "DATE_FORMAT(payment_date, '%Y-%m-%d')"],
            $days <= 366 => ['month', "DATE_FORMAT(payment_date, '%Y-%m')"],
            default => ['year', "DATE_FORMAT(payment_date, '%Y')"],
        };

        $rows = $this->listed($scope, $period)
            ->where('status', 'posted')
            ->selectRaw("{$column} as part, COUNT(*) as payment_count, SUM(amount_paid) as total, SUM(insurance_applied) as insurance")
            ->groupBy('part')
            ->orderByDesc($split === 'method' ? 'total' : 'part')
            ->toBase()
            ->get();

        return [
            $split,
            array_values($rows->map(fn (object $row): array => [
                'title' => match ($split) {
                    'method' => W::paymentMethod($row->part),
                    'date' => W::date($row->part),
                    'month' => CarbonImmutable::parse($row->part.'-01')->format('F Y'),
                    default => (string) $row->part,
                },
                'centavos' => (int) Money::toCentavos($row->total),
                'count' => (int) $row->payment_count,
            ])->all()),
            (int) $rows->sum(fn (object $row): int => (int) Money::toCentavos($row->insurance)),
        ];
    }

    /** The first payment Payment History lists, and its "Collected By" name (RepaymentResource). */
    private function latest(User $user, LindaScope $scope, ?LindaPeriod $period): LindaReply
    {
        $payment = $this->listed($scope, $period)->with('receivedByUser')->latest('payment_date')->orderByDesc('id')->first();
        $within = ($period === null ? '' : W::during($period).' ').W::forScope($scope);
        $links = LindaLinks::for($user, 'payment_history');

        if ($payment === null) {
            return $this->reply("No payments were recorded {$within}.", [], $links);
        }

        $name = trim((string) $payment->receivedByUser?->full_name);
        $date = $payment->payment_date->toDateString();
        $voided = $payment->status === 'voided';

        return $this->reply(
            ($name === ''
                ? "The most recent payment {$within}, dated ".W::date($date).', doesn\'t show who recorded it.'
                : "{$name} recorded the most recent payment {$within}, dated ".W::date($date).'.')
                .($voided ? ' That payment has been voided.' : ''),
            [LindaReply::list('Most recent payment', [[
                'title' => (string) $payment->receipt_number,
                'fields' => [
                    LindaReply::text('Recorded By', $name === '' ? '—' : $name),
                    LindaReply::money('Amount', (string) $payment->amount_paid),
                    LindaReply::date('Date', $date),
                    LindaReply::text('Method', W::paymentMethod($payment->method)),
                    LindaReply::text('Status', $voided ? 'Voided' : 'Completed'),
                ],
                'url' => '/payments/'.$payment->id,
            ]])],
            $links,
            loanIds: [(int) $payment->loan_id],
        );
    }

    /**
     * The payments Payment History lists for the scope and period, voided ones
     * included: the filters of RepaymentController::listAll().
     *
     * @return Builder<Repayment>
     */
    private function listed(LindaScope $scope, ?LindaPeriod $period): Builder
    {
        $onLoansOf = fn (array $branchIds) => Loan::query()->whereIn('branch_id', $branchIds)->select('id');

        return Repayment::query()
            ->when($scope->branchIds !== null, fn (Builder $q) => $q->whereIn('loan_id', $onLoansOf($scope->branchIds)))
            ->when($scope->branchId !== null, fn (Builder $q) => $q->whereIn('loan_id', $onLoansOf([$scope->branchId])))
            ->when($period !== null, fn (Builder $q) => $q
                ->whereDate('payment_date', '>=', $period->from->toDateString())
                ->whereDate('payment_date', '<=', $period->to->toDateString()));
    }
}
