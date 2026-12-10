<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\AmortizationSchedule;
use App\Models\ExistingLoanAdjustment;
use App\Models\Loan;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\AuditLogService;
use App\Services\CsvImport\ImportedLoanWriter;
use App\Services\LoanService;
use App\Services\LoanWriteTransaction;
use App\Services\RepaymentService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The replay (plan §3.2, D2, D3, D5): a registration's loan written, its
 * recorded penalties laid on, each past payment recorded in date order by the
 * real engine (RepaymentService::recordRepaymentOnLockedLoan(), in its
 * historical mode), the documented adjustments applied, and the summary read,
 * all in a transaction that is ALWAYS rolled back. Nothing here allocates,
 * schedules or charges money of its own.
 *
 * The preview reads its figures from it; the registration runs it again under
 * its locks and writes what it proves (RegistrationRegistrar).
 */
final class RegistrationReplay
{
    /** The summary's figures the user confirms and the registered loan must equal. */
    public const CONFIRMED_KEYS = [
        'principal_paid', 'interest_paid', 'penalty_paid',
        'outstanding_principal', 'outstanding_interest', 'outstanding_penalty',
        'insurance_owed', 'total_outstanding', 'next_due_date', 'next_due_amount',
    ];

    /** Each reconciliation component's figure in the summary. */
    public const COMPONENT_FIGURES = [
        'principal' => 'outstanding_principal',
        'interest' => 'outstanding_interest',
        'penalty' => 'outstanding_penalty',
        'insurance' => 'insurance_owed',
    ];

    public const PAID_IN_FULL_BEFORE = 'The payments before this one already pay the loan in full, so this payment can\'t be applied. Check its date and amount.';

    public function __construct(
        private readonly RegisteredLoanWriter $writer,
        private readonly RepaymentService $repayments,
    ) {}

    /**
     * @param  list<array{component: string, difference: int}>  $adjustments  each in centavos
     * @return array{
     *     loan: array{insurance_remaining_balance: string, status: string},
     *     periods: list<array<string, mixed>>,
     *     payments: list<array<string, mixed>>,
     *     before: array<string, string|null>,
     *     figures: array<string, string|null>,
     * }
     *
     * @throws ValidationException
     */
    public function run(RegistrationPlan $plan, int $registrationId, User $user, array $adjustments): array
    {
        return LoanWriteTransaction::rolledBack(function () use ($plan, $registrationId, $user, $adjustments): array {
            $loan = AuditLogService::withoutModelAuditing(fn (): Loan => $this->writer->write($plan, $registrationId, $user->id, Carbon::now()));

            $this->layPenalties($loan, $plan->penalties);
            $payments = AuditLogService::withoutModelAuditing(fn (): array => $this->replayPayments($loan, $plan, $user));
            $before = $this->figures($loan->refresh());

            if ($adjustments !== []) {
                $this->applyAdjustments($loan, $adjustments);
            }

            $loan->refresh();

            return [
                'loan' => [
                    'insurance_remaining_balance' => ImportedLoanWriter::pesos(LoanService::toCentavos((float) $loan->insurance_remaining_balance)),
                    'status' => (string) $loan->status,
                ],
                'periods' => $this->snapshot($loan),
                'payments' => $payments,
                'before' => $before,
                'figures' => $this->figures($loan),
            ];
        });
    }

    /**
     * The figures the registered loan is held to: the loan summary's
     * (RepaymentService::getLoanSummary()), as two-decimal strings.
     *
     * @return array<string, string|null>
     */
    public function figures(Loan $loan): array
    {
        $summary = $this->repayments->getLoanSummary($loan);
        $figures = [];

        foreach (self::CONFIRMED_KEYS as $key) {
            $value = $summary[$key] ?? null;

            $figures[$key] = match (true) {
                $value === null => null,
                $key === 'next_due_date' => (string) $value,
                default => ImportedLoanWriter::pesos(LoanService::toCentavos((float) $value)),
            };
        }

        return $figures;
    }

    /**
     * The record's penalties, on each period's penalty owed, so the payments
     * after them pay them first (D5: Lendy computes none before the as-of
     * date).
     *
     * @param  list<array{period_number: int, charged_on: string, amount: int, remarks: ?string}>  $penalties
     */
    private function layPenalties(Loan $loan, array $penalties): void
    {
        $byPeriod = [];

        foreach ($penalties as $penalty) {
            $byPeriod[$penalty['period_number']] = ($byPeriod[$penalty['period_number']] ?? 0) + $penalty['amount'];
        }

        foreach ($byPeriod as $period => $centavos) {
            DB::table('amortization_schedules')
                ->where('loan_id', $loan->id)
                ->where('period_number', $period)
                ->update(['penalty_amount' => ImportedLoanWriter::pesos($centavos)]);
        }
    }

    /**
     * Each past payment through the engine, in date order. A payment after
     * the loan is already paid in full is refused on its own amount.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    private function replayPayments(Loan $loan, RegistrationPlan $plan, User $user): array
    {
        $results = [];

        foreach ($plan->payments as $payment) {
            $loan->refresh();

            if ($loan->status === 'completed') {
                throw ValidationException::withMessages(["payments.{$payment['index']}.amount" => [self::PAID_IN_FULL_BEFORE]]);
            }

            $repayment = $this->repayments->recordRepaymentOnLockedLoan(
                $loan,
                $payment['amount'] / 100,
                $payment['payment_date'],
                $user,
                $payment['remarks'],
                $payment['method'],
                $payment['reference_number'],
                postToBooks: false,
                preview: true,
                historical: true,
            );

            $money = static fn (mixed $pesos): string => ImportedLoanWriter::pesos(LoanService::toCentavos((float) $pesos));

            $results[] = [
                'index' => $payment['index'],
                'sequence' => $payment['sequence'],
                'payment_date' => $payment['payment_date'],
                'amount' => ImportedLoanWriter::pesos($payment['amount']),
                'method' => $payment['method'],
                'reference_number' => $payment['reference_number'],
                'remarks' => $payment['remarks'],
                'principal_applied' => $money($repayment->principal_applied),
                'interest_applied' => $money($repayment->interest_applied),
                'penalty_applied' => $money($repayment->penalty_applied),
                'insurance_applied' => $money($repayment->insurance_applied),
                'overpayment' => $money($repayment->overpayment),
                'allocations' => $repayment->allocations()->orderBy('period_number')->get()
                    ->map(static fn ($row): array => [
                        'period_number' => (int) $row->period_number,
                        'principal' => $money($row->principal),
                        'interest' => $money($row->interest),
                        'penalty' => $money($row->penalty),
                    ])->values()->all(),
            ];
        }

        return $results;
    }

    /**
     * The documented reconciliation adjustments (plan §2.5), on the open
     * periods, as a balance adjustment restates them
     * (LoanAdjustmentService::applyBalanceAdjustment()): each period takes its
     * share of the difference by what it still owes of that component, the
     * remainder on the last; a reduction never takes a period below what was
     * paid on it. No journal: nothing about the history is posted. The
     * premium owed moves on the loan itself.
     *
     * @param  list<array{component: string, difference: int}>  $adjustments
     *
     * @throws ValidationException when there is no open period to carry a difference
     */
    private function applyAdjustments(Loan $loan, array $adjustments): void
    {
        $centavos = static fn (mixed $pesos): int => LoanService::toCentavos((float) $pesos);

        foreach ($adjustments as $adjustment) {
            $difference = $adjustment['difference'];

            if ($difference === 0) {
                continue;
            }

            if ($adjustment['component'] === 'insurance') {
                $loan->refresh();
                $owed = $centavos($loan->insurance_remaining_balance);
                self::assertLowerable($adjustment['component'], $owed, $difference);
                $loan->update(['insurance_remaining_balance' => ImportedLoanWriter::pesos($owed + $difference)]);

                continue;
            }

            [$dueColumn, $paidColumn] = match ($adjustment['component']) {
                'principal' => ['principal_due', 'principal_paid'],
                'interest' => ['interest_due', 'interest_paid'],
                default => ['penalty_amount', 'penalty_paid'],
            };

            $open = AmortizationSchedule::query()
                ->where('loan_id', $loan->id)
                ->whereIn('status', ['pending', 'partial', 'overdue'])
                ->orderBy('period_number')
                ->get()
                ->values();

            if ($open->isEmpty()) {
                throw ValidationException::withMessages(['component' => [sprintf(
                    'No period is left unpaid to carry the %s difference. Check the payments instead.',
                    mb_strtolower(ExistingLoanAdjustment::COMPONENT_WORDS[$adjustment['component']]),
                )]]);
            }

            $unpaid = $open->map(fn (AmortizationSchedule $s): int => max(0, $centavos($s->{$dueColumn}) - $centavos($s->{$paidColumn})))->all();
            self::assertLowerable($adjustment['component'], array_sum($unpaid), $difference);

            // Nothing of the component is owed on any open period: an increase
            // goes on the first open period.
            if (array_sum($unpaid) === 0) {
                $unpaid[0] = 1;
            }

            foreach (self::shares($difference, $unpaid) as $i => $share) {
                if ($share === 0) {
                    continue;
                }

                $schedule = $open[$i];
                $schedule->{$dueColumn} = ImportedLoanWriter::pesos($centavos($schedule->{$dueColumn}) + $share);
                $schedule->total_due = ImportedLoanWriter::pesos($centavos($schedule->principal_due) + $centavos($schedule->interest_due));

                $settled = $centavos($schedule->principal_paid) >= $centavos($schedule->principal_due)
                    && $centavos($schedule->interest_paid) >= $centavos($schedule->interest_due)
                    && $centavos($schedule->penalty_paid) >= $centavos($schedule->penalty_amount);

                if ($settled) {
                    $schedule->status = 'paid';
                }

                $schedule->save();
            }
        }

        $this->restateRemainingBalances($loan);
    }

    /**
     * A reduction is applied in full or refused, never skipped or cut short:
     * a step changed after the adjustment was documented can leave less owed
     * than it lowers, and a skipped one would still show as restated.
     *
     * @throws ValidationException when the reduction is more than is owed
     */
    private static function assertLowerable(string $component, int $owed, int $difference): void
    {
        if ($difference >= 0 || $owed + $difference >= 0) {
            return;
        }

        $words = mb_strtolower(ExistingLoanAdjustment::COMPONENT_WORDS[$component]);

        throw ValidationException::withMessages(['component' => [sprintf(
            $owed === 0
                ? 'Lendy\'s %1$s is already %2$s, so it can\'t be lowered by %3$s. Check the payments and the schedule, then record the adjustment again.'
                : 'Lendy\'s %1$s is %2$s, so it can\'t be lowered by %3$s. Check the payments and the schedule, then record the adjustment again.',
            $words,
            Money::format($owed),
            Money::format(-$difference),
        )]]);
    }

    /**
     * Each open period's `remaining_balance`, run down from the unpaid
     * principal in period order, as a balance adjustment restates it.
     */
    private function restateRemainingBalances(Loan $loan): void
    {
        $centavos = static fn (mixed $pesos): int => LoanService::toCentavos((float) $pesos);

        $open = AmortizationSchedule::query()
            ->where('loan_id', $loan->id)
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->orderBy('period_number')
            ->get();

        $unpaid = static fn (AmortizationSchedule $s): int => max(0, $centavos($s->principal_due) - $centavos($s->principal_paid));
        $balance = $open->sum($unpaid);

        foreach ($open as $schedule) {
            $balance -= $unpaid($schedule);
            $schedule->update(['remaining_balance' => ImportedLoanWriter::pesos($balance)]);
        }
    }

    /**
     * `$amount` centavos split by `$weights`, adding up exactly, the remainder
     * on the last weighted period; a reduction never takes a period below 0
     * of its weight (what it still owes), the excess moving to the periods
     * before it. LoanAdjustmentService::balanceAdjustmentShares()'s rule.
     *
     * @param  list<int>  $weights
     * @return list<int>
     */
    public static function shares(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        $shares = array_fill(0, count($weights), 0);
        $owing = array_keys(array_filter($weights, static fn (int $w): bool => $w > 0));
        $last = end($owing);

        foreach ($owing as $i) {
            if ($i !== $last) {
                $shares[$i] = (int) round($amount * $weights[$i] / $total);
            }
        }

        $shares[$last] = $amount - array_sum($shares);

        if ($amount >= 0) {
            return $shares;
        }

        $excess = 0;

        foreach (array_reverse($owing) as $i) {
            $wanted = $shares[$i] + $excess;
            $shares[$i] = max($wanted, -$weights[$i]);
            $excess = $wanted - $shares[$i];
        }

        return $shares;
    }

    /**
     * Every period as the replay left it: the columns the registration lays on
     * the registered loan's rows.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshot(Loan $loan): array
    {
        return DB::table('amortization_schedules')
            ->where('loan_id', $loan->id)
            ->orderBy('period_number')
            ->get()
            ->map(static function (object $row): array {
                $values = (array) $row;
                unset($values['id'], $values['loan_id'], $values['created_at'], $values['updated_at']);

                return $values;
            })
            ->values()
            ->all();
    }
}
