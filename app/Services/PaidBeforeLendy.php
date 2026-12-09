<?php

namespace App\Services;

use App\Models\AmortizationSchedule;
use App\Models\Borrower;
use App\Models\HistoricalPayment;
use App\Models\Loan;
use App\Models\Repayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What a loan that came from outside Lendy (Loan::isImported()) was paid
 * before it entered Lendy, in whole centavos. No receipt here records it, so
 * every reader of Total Paid adds it, and Total Paid agrees with Principal
 * Paid and Interest Paid, which read the periods.
 *
 * Two sources:
 *
 * - **A registered existing loan** (Loan::isRegisteredExisting(), the Existing
 *   Loans wizard): its `historical_payments`, the cooperative's own receipts,
 *   each allocated by the release engine's replay. Its parts are the table's
 *   sums (principal, interest, penalty, insurance premium and any
 *   overpayment) and `total` is the payments' amounts added up. On a Share
 *   Capital Build-Up loan what the replay left over is the build-up the
 *   payment recorded (`build_up`, as a Lendy payment's would be credited),
 *   never an overpayment; it was credited to nothing and posts nothing. Each
 *   payment is its own dated Ledger line, "Recorded at registration".
 *
 * - **A loan the CSV importer brought in** (and the Add Existing Loan quick
 *   entry, which writes the same record): its file states it as the Loan
 *   Amount less the Loan Balance (principal) and the Interest Amount less the
 *   Interest Balance (interest). The importer lays those amounts on the
 *   schedule's paid columns and records no payment for them, so they are
 *   read back as each part paid on the periods less what the posted payments
 *   applied to it. A payment after the import adds to both sides and its void
 *   takes it off both, so the figure never moves. Its Ledger row is "Paid
 *   before the loan was imported". It has no premium, build-up or
 *   overpayment part.
 *
 * Nothing is stored, so nothing stored is rewritten. One figure for every
 * screen: the loan's Ledger (LoanLedgerService), and Total Paid wherever it is
 * shown: the loan summary's `total_repaid`, the Statement of Account, the
 * member overview, the Subsidiary Ledger and the Member Portal. A loan that
 * entered Lendy through an application always reads 0.
 */
final class PaidBeforeLendy
{
    /** The parts the schedule's paid columns hold. */
    private const PARTS = ['principal', 'interest', 'penalty'];

    /** A registered loan's parts, by `historical_payments` column. */
    private const HISTORICAL_COLUMNS = [
        'principal' => 'principal_applied',
        'interest' => 'interest_applied',
        'penalty' => 'penalty_applied',
        'insurance' => 'insurance_applied',
        'overpayment' => 'overpayment',
        'total' => 'amount',
    ];

    private const NONE = ['principal' => 0, 'interest' => 0, 'penalty' => 0, 'insurance' => 0, 'build_up' => 0, 'overpayment' => 0, 'total' => 0];

    /**
     * @param  iterable<AmortizationSchedule>|null  $schedules  the loan's periods, when the caller has them
     * @param  iterable<Repayment>|null  $repayments  the loan's payments, any status, when the caller has them
     * @return array{principal: int, interest: int, penalty: int, insurance: int, build_up: int, overpayment: int, total: int}
     */
    public static function forLoan(Loan $loan, ?iterable $schedules = null, ?iterable $repayments = null): array
    {
        if (! $loan->isImported()) {
            return self::NONE;
        }

        if ($loan->isRegisteredExisting()) {
            return self::historicalByLoan([$loan->id])[$loan->id] ?? self::NONE;
        }

        $paid = self::sumParts($schedules ?? $loan->amortizationSchedules()->get(), '_paid');
        $applied = $repayments === null
            ? self::appliedByLoan([$loan->id])[$loan->id] ?? ['principal' => 0, 'interest' => 0, 'penalty' => 0]
            : self::sumParts(collect($repayments)->where('status', 'posted'), '_applied');

        $parts = [];

        foreach (self::PARTS as $part) {
            $parts[$part] = $paid[$part] - $applied[$part];
        }

        return [...self::NONE, ...$parts, 'total' => array_sum($parts)];
    }

    /**
     * What came in before Lendy on the days `$from` to `$to` (Y-m-d, either
     * open), in centavos, each on the day the loan's Ledger dates it: a
     * registered loan's payments on their own dates, an imported loan's
     * figure on its release date.
     */
    public static function totalBetween(Loan $loan, ?string $from, ?string $to, ?iterable $schedules = null, ?iterable $repayments = null): int
    {
        if (! $loan->isImported()) {
            return 0;
        }

        if ($loan->isRegisteredExisting()) {
            return LoanService::toCentavos((float) HistoricalPayment::query()
                ->where('loan_id', $loan->id)
                ->when($from !== null, fn (Builder $q) => $q->whereDate('payment_date', '>=', $from))
                ->when($to !== null, fn (Builder $q) => $q->whereDate('payment_date', '<=', $to))
                ->sum('amount'));
        }

        $releasedOn = $loan->released_at?->toDateString();

        if ($releasedOn === null || ($from !== null && $releasedOn < $from) || ($to !== null && $releasedOn > $to)) {
            return 0;
        }

        return self::forLoan($loan, $schedules, $repayments)['total'];
    }

    /**
     * forLoan()'s total for each such loan among `$loanIds`, in a few grouped
     * queries. A loan with nothing paid before Lendy has no key.
     *
     * @param  list<int>  $loanIds
     * @return array<int, int> centavos by loan id
     */
    public static function totalsByLoan(array $loanIds): array
    {
        return array_filter(
            array_map(fn (array $parts): int => $parts['total'], self::partsByLoan($loanIds)),
            fn (int $total): bool => $total !== 0,
        );
    }

    /**
     * forLoan() for each loan from outside Lendy among `$loanIds`, part by
     * part, in a few grouped queries. Every such loan has a key.
     *
     * @param  list<int>  $loanIds
     * @return array<int, array{principal: int, interest: int, penalty: int, insurance: int, build_up: int, overpayment: int, total: int}> centavos by loan id
     */
    public static function partsByLoan(array $loanIds): array
    {
        $outside = $loanIds === [] ? collect() : Loan::query()
            ->whereIn('id', $loanIds)
            ->where(fn (Builder $q) => $q->whereNotNull('external_loan_no')->orWhereNotNull('imported_arrears_baseline'))
            ->get(['id', 'registration_source']);

        if ($outside->isEmpty()) {
            return [];
        }

        $registered = $outside->where('registration_source', Loan::REGISTRATION_SOURCE_EXISTING_LOAN)
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        $imported = $outside->whereNotIn('id', $registered)
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();

        $byLoan = [];
        $historical = self::historicalByLoan($registered);

        foreach ($registered as $loanId) {
            $byLoan[$loanId] = $historical[$loanId] ?? self::NONE;
        }

        if ($imported === []) {
            return $byLoan;
        }

        $paid = self::sumsByLoan(DB::table('amortization_schedules')->whereIn('loan_id', $imported), '_paid');
        $applied = self::appliedByLoan($imported);

        foreach ($imported as $loanId) {
            $parts = [];

            foreach (self::PARTS as $part) {
                $parts[$part] = ($paid[$loanId][$part] ?? 0) - ($applied[$loanId][$part] ?? 0);
            }

            $byLoan[$loanId] = [...self::NONE, ...$parts, 'total' => array_sum($parts)];
        }

        return $byLoan;
    }

    /**
     * A registered loan's past payments added up, part by part, by loan.
     *
     * @param  list<int>  $loanIds
     * @return array<int, array{principal: int, interest: int, penalty: int, insurance: int, build_up: int, overpayment: int, total: int}>
     */
    private static function historicalByLoan(array $loanIds): array
    {
        if ($loanIds === []) {
            return [];
        }

        $select = implode(', ', array_map(
            fn (string $part, string $column): string => "COALESCE(SUM({$column}), 0) as {$part}",
            array_keys(self::HISTORICAL_COLUMNS),
            self::HISTORICAL_COLUMNS,
        ));

        $buildUpLoans = array_flip(self::buildUpLoanIds($loanIds));

        return DB::table('historical_payments')
            ->whereIn('loan_id', $loanIds)
            ->groupBy('loan_id')
            ->selectRaw("loan_id, {$select}")
            ->get()
            ->mapWithKeys(function (object $row) use ($buildUpLoans): array {
                $parts = array_map(
                    fn (string $part): int => LoanService::toCentavos((float) $row->{$part}),
                    array_combine(array_keys(self::HISTORICAL_COLUMNS), array_keys(self::HISTORICAL_COLUMNS)),
                );
                $buildUp = isset($buildUpLoans[(int) $row->loan_id]) ? $parts['overpayment'] : 0;

                return [(int) $row->loan_id => [...self::NONE, ...$parts, 'build_up' => $buildUp, 'overpayment' => $parts['overpayment'] - $buildUp]];
            })
            ->all();
    }

    /**
     * Which of `$loanIds` take their payments' excess as build-up, by the
     * engine's rule (RepaymentService::creditsBuildUp()): a Share Capital
     * Build-Up loan (`scb_amount` above zero) of a member. A past payment's
     * excess on one is its recorded build-up; on any other loan, an
     * overpayment, as the engine would read it.
     *
     * @param  list<int>  $loanIds
     * @return list<int>
     */
    public static function buildUpLoanIds(array $loanIds): array
    {
        return $loanIds === [] ? [] : Loan::query()
            ->join('borrowers', 'borrowers.id', '=', 'loans.borrower_id')
            ->whereIn('loans.id', $loanIds)
            ->where('loans.scb_amount', '>', 0)
            ->whereNotIn('borrowers.status', Borrower::NON_MEMBER_STATUSES)
            ->pluck('loans.id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * A past payment's excess over what it paid, split as forLoan() does: its
     * recorded build-up on a member's Share Capital Build-Up loan
     * (buildUpLoanIds()), else an overpayment, in centavos.
     *
     * @return array{build_up: int, overpayment: int}
     */
    public static function excessOf(Loan $loan, HistoricalPayment $payment): array
    {
        $excess = LoanService::toCentavos((float) $payment->overpayment);

        return RepaymentService::creditsBuildUp($loan)
            ? ['build_up' => $excess, 'overpayment' => 0]
            : ['build_up' => 0, 'overpayment' => $excess];
    }

    /**
     * What the posted payments applied to each part, by loan.
     *
     * @param  list<int>  $loanIds
     * @return array<int, array{principal: int, interest: int, penalty: int}>
     */
    private static function appliedByLoan(array $loanIds): array
    {
        return self::sumsByLoan(
            DB::table('repayments')->whereIn('loan_id', $loanIds)->where('status', 'posted'),
            '_applied',
        );
    }

    /**
     * Each part's column (`principal{$suffix}`, …) added up per loan, in centavos.
     *
     * @return array<int, array{principal: int, interest: int, penalty: int}>
     */
    private static function sumsByLoan(QueryBuilder $rows, string $suffix): array
    {
        $select = implode(', ', array_map(
            fn (string $part): string => "COALESCE(SUM({$part}{$suffix}), 0) as {$part}",
            self::PARTS,
        ));

        return $rows->groupBy('loan_id')
            ->selectRaw("loan_id, {$select}")
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->loan_id => array_combine(
                self::PARTS,
                array_map(fn (string $part): int => LoanService::toCentavos((float) $row->{$part}), self::PARTS),
            )])
            ->all();
    }

    /**
     * @param  iterable<object>  $rows
     * @return array{principal: int, interest: int, penalty: int}
     */
    private static function sumParts(iterable $rows, string $suffix): array
    {
        $sums = ['principal' => 0, 'interest' => 0, 'penalty' => 0];

        foreach ($rows as $row) {
            foreach (self::PARTS as $part) {
                $sums[$part] += LoanService::toCentavos((float) ($row->{$part.$suffix} ?? 0));
            }
        }

        return $sums;
    }
}
