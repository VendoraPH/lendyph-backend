<?php

namespace App\Services;

use App\Http\Resources\LoanResource;
use App\Models\AmortizationSchedule;
use App\Models\Borrower;
use App\Models\Loan;
use App\Models\Repayment;
use App\Models\ShareCapitalLedger;
use App\Services\Accounting\AllowanceCalculator;
use App\Services\Accounting\PostingRules;
use App\Services\Dashboard\LoanScope;
use Carbon\Carbon;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator as PagePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class ReportService
{
    /**
     * Days past due before a loan counts towards Portfolio at Risk.
     *
     * PAR>30 is the standard cooperative/microfinance measure and is what the
     * dashboard labels the figure ("At Risk (>30d overdue)"), so a schedule due
     * exactly 30 days ago is NOT yet at risk — it is the last day of the 1–30
     * aging bucket.
     */
    private const PAR_THRESHOLD_DAYS = 30;

    /**
     * How many products Portfolio by Product's share names before the rest
     * become its `other` row: #614's product donut names four.
     */
    private const OUTSTANDING_SHARE_NAMED = 4;

    /**
     * Decimal places an interest-rate figure is reported to: the scale of
     * `loans.interest_rate`. An average over loans that share one rate IS that
     * stored rate, so any fewer places would misreport a 2.1234% product as
     * 2.12%.
     */
    private const RATE_SCALE = 4;

    /**
     * A `loans.deductions` value that holds items.
     */
    private const HAS_DEDUCTION_ITEMS_SQL = "JSON_TYPE(loans.deductions) IN ('ARRAY', 'OBJECT')";

    /**
     * Borrower::full_name in SQL: first, middle, last and suffix, empty parts
     * dropped (the same expression CollateralRegister orders its groups by).
     */
    private const BORROWER_NAME_SQL = "CONCAT_WS(' ', NULLIF(borrowers.first_name, ''), NULLIF(borrowers.middle_name, ''), NULLIF(borrowers.last_name, ''), NULLIF(borrowers.suffix, ''))";

    /**
     * Each `loans.status` as the app's screens word it (LOAN_STATUS_LABELS in
     * the frontend), for the statement's Status line.
     *
     * @var array<string, string>
     */
    private const LOAN_STATUS_LABELS = [
        'draft' => 'Draft',
        'for_review' => 'For Approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'released' => 'Current',
        'ongoing' => 'Current',
        'completed' => 'Completed',
        'defaulted' => 'Defaulted',
        'restructured' => 'Restructured',
        'void' => 'Voided',
    ];

    /**
     * Adjustments that rewrite a saved schedule's figures, with how the
     * statement's note names each.
     *
     * @var array<string, string>
     */
    private const SCHEDULE_RESTATING_ADJUSTMENTS = [
        'balance_adjustment' => 'balance adjustment',
        'restructure' => 'restructure',
        'term_extension' => 'term extension',
    ];

    /**
     * Ever-released loans that make a member a repeat member.
     */
    private const REPEAT_MEMBER_LOANS = 2;

    /**
     * Loan-loss provision rate per aging bucket, keyed exactly as
     * {@see self::agingReport()} keys its buckets.
     *
     * These are POLICY, not arithmetic: 5 / 15 / 25 / 50 % is the conventional
     * cooperative allowance ladder, but every board may set its own. They live
     * in a class constant only because there is no settings table for them
     * yet — that is where they belong the moment one deployment needs to
     * differ from another.
     *
     * @var array<string, float>
     */
    public const PROVISION_RATES = [
        '1_30' => 0.05,
        '31_60' => 0.15,
        '61_90' => 0.25,
        'over_90' => 0.50,
    ];

    /**
     * Peso figures added in whole centavos, so a total of figures that are each
     * exact to the centavo is exact too.
     *
     * @param  iterable<mixed>  $figures
     */
    private static function sumOfFigures(iterable $figures): float
    {
        $centavos = 0;

        foreach ($figures as $figure) {
            $centavos += (int) round((float) $figure * 100);
        }

        return round($centavos / 100, 2);
    }

    /**
     * `$part` as a percentage of `$whole`, from whole centavos, rounded half up
     * to two places; null when the whole is 0, which has no parts.
     *
     * Not forced to add up to 100 across a set: three equal thirds are 33.33
     * each, which is what each of them is.
     */
    private static function sharePercent(float $part, float $whole): ?float
    {
        $wholeCentavos = (int) round($whole * 100);

        if ($wholeCentavos <= 0) {
            return null;
        }

        $partCentavos = (int) round($part * 100);

        // Hundredths of a percent, rounded half up in integers.
        return intdiv($partCentavos * 10000 * 2 + $wholeCentavos, $wholeCentavos * 2) / 100;
    }

    /**
     * The footer of a report table: each named column of `$rows` added up, a
     * `money` column in whole centavos and a `count` column as an integer. A
     * row missing a figure adds nothing. In the order the columns are named.
     *
     * The server sends these so the screen never adds up a column itself.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, 'money'|'count'>  $columns
     * @return array<string, float|int>
     */
    private static function columnTotals(array $rows, array $columns): array
    {
        $totals = [];

        foreach ($columns as $key => $kind) {
            $values = array_map(fn (array $row): mixed => $row[$key] ?? 0, $rows);

            $totals[$key] = $kind === 'count'
                ? array_sum(array_map('intval', $values))
                : self::sumOfFigures($values);
        }

        return $totals;
    }

    public function statementOfAccount(Loan $loan): array
    {
        $loan->load('borrower', 'loanProduct', 'branch', 'accountOfficer', 'amortizationSchedules');

        $allRepayments = $loan->repayments()
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();
        $repayments = $allRepayments->where('status', 'posted')->values();
        $schedules = $loan->amortizationSchedules;

        // The money received: every posted receipt, plus, on a loan the CSV
        // importer brought in, what its file says was paid before the import
        // (PaidBeforeLendy), the Ledger's "Paid before the loan was imported"
        // line, which no receipt records.
        $paidBeforeImport = PaidBeforeLendy::forLoan($loan, $schedules, $allRepayments);
        $receiptsCentavos = $repayments->sum(fn ($r) => LoanService::toCentavos((float) $r->amount_paid));
        $totalPaid = ($receiptsCentavos + $paidBeforeImport['total']) / 100;

        $outstandingPrincipal = $schedules->sum(fn ($s) => max(0, (float) $s->principal_due - (float) $s->principal_paid));
        $outstandingInterest = $schedules->sum(fn ($s) => max(0, (float) $s->interest_due - (float) $s->interest_paid));
        $outstandingPenalty = $schedules->sum(fn ($s) => max(0, (float) $s->penalty_amount - (float) $s->penalty_paid));

        // Build transaction ledger with running balances.
        //
        // `principal_balance` is the Principal Balance column: it opens at the
        // principal and closes on the Ledger tab's principal, because it walks
        // the same rows.
        //
        // `running_balance` keeps its older meaning, principal plus premium. It
        // opens at principal + the insurance premium owed before any payment
        // collected it (what is still owed plus what the posted payments
        // collected, so premium a restructure carried over is in it too), and
        // each payment takes off its principal and its premium, so that after
        // the last line it lands on Loan::$outstanding_balance. On a
        // restructured source the line for what moved takes the principal, and
        // the premium carried out stays in the figure, since no ledger row
        // states it.
        //
        // A restructured loan's premium owed was zeroed when the restructure
        // carried it to the new loan, so what it carried out is added back
        // from the released new loan's `insurance_carried_over`, which never
        // changes after that release: the opening stays the same over time.
        $centavosOf = fn (mixed $pesos): int => (int) round((float) $pesos * 100);
        // On a registered existing loan its past payments collected premium
        // too, and its reconciliation may have moved what is owed of it.
        $premiumCollected = $repayments->sum(fn ($r) => $centavosOf($r->insurance_applied))
            + $paidBeforeImport['insurance'] - $this->reconciledPremium($loan);
        $premiumCarriedOut = $loan->status === 'restructured'
            ? $centavosOf($loan->restructuredInto()->whereNotNull('released_at')->sum('insurance_carried_over'))
            : 0;
        $openingCentavos = $centavosOf($loan->principal_amount) + $centavosOf($loan->insurance_remaining_balance) + $premiumCollected + $premiumCarriedOut;
        $openingBalance = $openingCentavos / 100;

        $transactions = $this->statementLines($loan, $allRepayments, $openingCentavos);
        $receivedParts = $this->statementPaidParts($transactions, $paidBeforeImport);
        ['rows' => $rowNotes, 'note' => $extensionNote] = $this->extensionNotes($loan);

        // The demand letter's arrears, worked out here so the letter computes
        // nothing: what each period still owes on each part, never below 0,
        // in whole centavos; how many days late it is today; and whether it
        // is in arrears (due before today with something still owed). A
        // period's `status` is not trusted for that, because it only turns
        // `overdue` when the nightly run reaches it.
        $today = Carbon::today();
        $centavos = fn (mixed $pesos): int => (int) round((float) $pesos * 100);
        $owed = fn (mixed $due, mixed $paid): int => max(0, $centavos($due) - $centavos($paid));

        $schedule = $schedules->map(function ($s) use ($today, $owed, $centavos, $loan, $rowNotes) {
            $totalDue = $centavos($s->total_due) + $centavos($s->penalty_amount);
            $buildUp = PersistedScheduleFigures::shareCapitalBuildUpCentavos($loan, $s);
            $remaining = [
                'principal' => $owed($s->principal_due, $s->principal_paid),
                'interest' => $owed($s->interest_due, $s->interest_paid),
                'penalty' => $owed($s->penalty_amount, $s->penalty_paid),
            ];
            $amountDue = array_sum($remaining);
            $daysOverdue = $s->due_date->lt($today) ? (int) $s->due_date->diffInDays($today) : 0;

            return [
                'period_number' => $s->period_number,
                'due_date' => $s->due_date->toDateString(),
                // The statement's Beginning Balance column, built as
                // AmortizationScheduleResource builds it: the period's
                // remaining balance plus its principal due, to the centavo.
                'beginning_balance' => round((float) $s->remaining_balance + (float) $s->principal_due, 2),
                'principal_due' => (float) $s->principal_due,
                'interest_due' => (float) $s->interest_due,
                // The row's principal, interest and penalty, as printed in it.
                'total_due' => $totalDue / 100,
                'build_up_due' => $buildUp / 100,
                'total_payment' => ($totalDue + $buildUp) / 100,
                'principal_paid' => (float) $s->principal_paid,
                'interest_paid' => (float) $s->interest_paid,
                // The row's Paid: principal and interest, as on the Due/Past
                // Due list.
                'amount_paid' => round((float) $s->principal_paid + (float) $s->interest_paid, 2),
                // The parts of `total_due` paid, penalty included, so Total Due
                // less this is the row's Balance.
                'total_paid' => ($centavos($s->principal_paid) + $centavos($s->interest_paid) + $centavos($s->penalty_paid)) / 100,
                'penalty_amount' => (float) $s->penalty_amount,
                'penalty_paid' => (float) $s->penalty_paid,
                'status' => $s->status,
                'remaining' => array_map(fn (int $part): float|int => $part / 100, $remaining),
                'amount_due' => $amountDue / 100,
                // What the period still owes, principal, interest and
                // penalty: the statement's Balance column (decision 6).
                'amount_remaining' => $amountDue / 100,
                'days_overdue' => $daysOverdue,
                'is_overdue' => $daysOverdue > 0 && $amountDue > 0,
                // Why an extension closed this period or added it; null otherwise.
                'note' => $rowNotes[$s->id] ?? null,
            ];
        })->values()->toArray();

        $scheduleTotals = self::columnTotals($schedule, [
            'principal_due' => 'money',
            'interest_due' => 'money',
            'penalty_amount' => 'money',
            'total_due' => 'money',
            'build_up_due' => 'money',
            'total_payment' => 'money',
            'amount_paid' => 'money',
            'total_paid' => 'money',
        ]);
        // The statement's Balance column: what the periods still owe.
        $scheduleTotals['balance'] = self::sumOfFigures(array_column($schedule, 'amount_remaining'));

        $arrears = array_values(array_filter($schedule, fn (array $row): bool => $row['is_overdue']));
        $demandTotals = [
            'principal' => self::sumOfFigures(array_column(array_column($arrears, 'remaining'), 'principal')),
            'interest' => self::sumOfFigures(array_column(array_column($arrears, 'remaining'), 'interest')),
            'penalty' => self::sumOfFigures(array_column(array_column($arrears, 'remaining'), 'penalty')),
            'amount_due' => self::sumOfFigures(array_column($arrears, 'amount_due')),
            // The insurance premium still owed, beside the table: a payment
            // takes it before any period, so the demand includes it.
            'insurance_owed' => $arrears === [] ? 0 : max(0, $centavosOf($loan->insurance_remaining_balance)) / 100,
        ];
        $totalDemanded = ($centavosOf($demandTotals['amount_due']) + $centavosOf($demandTotals['insurance_owed'])) / 100;

        // Late, not merely due: unpaid and past the due date plus the loan's
        // grace, the same helper and figure as GET /loans/{id}/summary
        // `overdue_amount` (decision 6). The demand letter's `is_overdue`
        // above stays on the bare due date.
        $overdueCentavos = AmortizationSchedule::lateUnpaid($schedules, $loan->grace_period_days, $today)
            ->sum(fn ($s) => $owed($s->principal_due, $s->principal_paid)
                + $owed($s->interest_due, $s->interest_paid)
                + $owed($s->penalty_amount, $s->penalty_paid));

        return [
            'loan' => [
                'loan_account_number' => $loan->loan_account_number,
                // An imported loan has no LN- number: the file's own Loan No.
                // names it, the statement's reference included.
                'external_loan_no' => $loan->external_loan_no,
                'application_number' => $loan->application_number,
                'display_number' => $loan->displayNumber(),
                // How the loan entered Lendy, as the loan page says it, so a
                // registered loan reads in registration words even with no
                // past payment on its statement.
                'registration_source' => $loan->registration_source ?? Loan::REGISTRATION_SOURCE_APPLICATION,
                'registration_source_label' => LoanResource::REGISTRATION_SOURCE_WORDS[$loan->registration_source ?? Loan::REGISTRATION_SOURCE_APPLICATION] ?? null,
                'principal_amount' => (float) $loan->principal_amount,
                'interest_rate' => (float) $loan->interest_rate,
                'interest_rate_frequency' => $loan->interest_rate_frequency?->value,
                'interest_method' => $loan->interest_method,
                'term' => $loan->term,
                'term_unit' => $loan->term_unit?->value,
                'frequency' => $loan->frequency,
                'start_date' => $loan->start_date?->toDateString(),
                'maturity_date' => $loan->maturity_date?->toDateString(),
                'status' => $loan->status,
                'status_label' => self::statementStatusLabel($loan, $overdueCentavos),
                'has_build_up' => $centavosOf($loan->scb_amount) > 0,
                // The statement's Account Particulars, in words.
                'product_name' => $loan->loanProduct?->name,
                'released_at' => $loan->released_at?->toDateString(),
                'member_address' => $loan->borrower->address,
                'branch_name' => $loan->branch?->name,
                'account_officer_name' => $loan->accountOfficer?->full_name,
                'payment_frequency' => self::frequencyLabel($loan->frequency),
                'interest_type' => self::interestTypeLabel($loan->interest_method),
                'term_label' => self::termLabel($loan),
                'rate_label' => self::rateLabel($loan),
                'extensions_count' => (int) $loan->extension_count,
            ],
            'borrower' => [
                'borrower_code' => $loan->borrower->borrower_code,
                'full_name' => $loan->borrower->full_name,
                'address' => $loan->borrower->address,
            ],
            'transactions' => $transactions,
            'transaction_totals' => [
                ...self::columnTotals($transactions, ['debit' => 'money', 'credit' => 'money', 'overpayment_applied' => 'money']),
                // The Receipt Amount column: the posted receipts, its own lines,
                // and a registered existing loan's past payments, each its own
                // line. Not `summary.total_paid` on a CSV-imported loan, which
                // adds what was paid before the import on a line with no amount.
                'amount_paid' => ($receiptsCentavos + ($loan->isRegisteredExisting() ? $paidBeforeImport['total'] : 0)) / 100,
            ],
            'amortization_schedule' => $schedule,
            'schedule_note' => self::joinedNotes($this->scheduleNote($loan), $extensionNote),
            'schedule_totals' => $scheduleTotals,
            // Everything in arrears today plus, when there are arrears, the
            // insurance premium still owed (payments take it first): the
            // demand letter's total. Then its table's column totals over the
            // rows with `is_overdue`, and the premium as its own figure.
            'total_demanded' => $totalDemanded,
            'demand_totals' => $demandTotals,
            'summary' => [
                'total_paid' => $totalPaid,
                // The money received, by what it went to: these add up to
                // `total_paid`. `overpayment_paid` is an excess a payment could
                // not credit anywhere, normally 0.
                ...$receivedParts,
                // The part of `total_paid` paid before the import, inside the
                // parts above; 0 on a loan that was not imported.
                'paid_before_import' => $paidBeforeImport['total'] / 100,
                'opening_balance' => $openingBalance,
                'outstanding_principal' => round($outstandingPrincipal, 2),
                'outstanding_interest' => round($outstandingInterest, 2),
                'outstanding_penalty' => round($outstandingPenalty, 2),
                // Canonical principal-side balance (Loan::$outstanding_balance):
                // the closing figure of the running-balance ledger above.
                'principal_balance' => $loan->outstanding_balance,
                // The insurance premium the release left owed, still owed.
                'insurance_owed' => max(0, $centavosOf($loan->insurance_remaining_balance)) / 100,
                // The principal, interest and penalty still unpaid on late
                // periods (past grace): the Past Due figure, equal to the loan
                // summary's `overdue_amount`. The premium is never past due.
                'overdue_amount' => $overdueCentavos / 100,
                // Everything still owed — the amount to settle the loan today,
                // the insurance premium owed included (as `total_payable`).
                'outstanding_balance' => ($centavosOf($outstandingPrincipal) + $centavosOf($outstandingInterest)
                    + $centavosOf($outstandingPenalty) + max(0, $centavosOf($loan->insurance_remaining_balance))) / 100,
            ],
            'as_of' => $today->toDateString(),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * The statement's Transaction History: the lines of the loan's Ledger
     * (LoanLedgerService), in its order. The release is the first line, then
     * its penalty charges, payments, waivers, extension interest and
     * adjustments, as they happened.
     *
     * The Debit total less the Credit total is what is owed: the summary's
     * `outstanding_balance`. So when the loan had a premium owed, the line after
     * the release debits it: what is still owed plus what posted payments
     * collected. A restructure's premium carried out is not in it, since nothing
     * here credits it back.
     *
     * Every line that is not voided has parts that lower the balance when
     * positive and raise it when negative, so credit - debit equals its
     * principal, interest, penalty and premium, and `principal_balance` steps
     * down by `principal_applied`. A payment's `amount_paid` is the full receipt:
     * its `credit` plus `build_up_applied` and `overpayment_applied` (the excess
     * it did not credit to build-up), which aren't debt and lower no balance. A
     * line that isn't a payment receives no money: its `amount_paid` is 0 and its
     * figure sits in `credit` when it lowered what is owed, `debit` when it
     * raised it.
     *
     * A voided payment stays listed, marked `voided`, so a member holding its
     * receipt can see what happened to it. Its `amount_paid` is the receipt's,
     * its `debit`, `credit` and parts are empty, and no balance or total moves.
     * Its void has no line: together they moved nothing.
     *
     * @param  Collection<int, Repayment>  $repayments  every payment on the loan, voided ones included, in statement order
     * @return list<array<string, mixed>>
     */
    private function statementLines(Loan $loan, Collection $repayments, int $openingCentavos): array
    {
        $centavosOf = fn (mixed $pesos): int => (int) round((float) $pesos * 100);
        $rows = app(LoanLedgerService::class)->forLoan($loan)['rows'];

        // With a release line, the balances open there. A loan with no release
        // date has no Ledger rows, so its balances open at the principal.
        $principalCentavos = $rows === [] ? $centavosOf($loan->principal_amount) : 0;
        $runningCentavos = $rows === [] ? $openingCentavos : $openingCentavos - $centavosOf($loan->principal_amount);
        $balances = function (int $principal, int $premium) use (&$principalCentavos, &$runningCentavos): array {
            $principalCentavos -= $principal;
            $runningCentavos -= $principal + $premium;

            return [
                'principal_balance' => $principalCentavos / 100,
                // An alias of `principal_balance`, for one release.
                'balance' => $principalCentavos / 100,
                'running_balance' => max(0, $runningCentavos) / 100,
            ];
        };

        $paymentLine = function (Repayment $r, ?array $row) use ($centavosOf, $balances): array {
            $voided = $r->status !== 'posted';
            $reducesDebt = $centavosOf($r->principal_applied) + $centavosOf($r->interest_applied)
                + $centavosOf($r->penalty_applied) + $centavosOf($r->insurance_applied);
            $description = $row['description'] ?? trim('Payment '.($r->receipt_number ?? '').($voided ? ' (voided)' : ''));

            return [
                'type' => 'payment',
                'kind' => $row['kind'] ?? 'repayment',
                'voided' => $voided,
                'date' => $r->payment_date->toDateString(),
                'receipt_number' => $r->receipt_number,
                // The statement's Method and Particulars columns.
                'payment_method' => self::paymentMethodLabel($r->method),
                'reference_number' => $r->reference_number,
                'description' => $description,
                'particulars' => $description,
                'amount_paid' => (float) $r->amount_paid,
                // The statement's two-column form: what the payment took off the debt.
                'debit' => null,
                'credit' => $voided ? null : $reducesDebt / 100,
                'insurance_applied' => $voided ? 0.0 : (float) $r->insurance_applied,
                'principal_applied' => $voided ? 0.0 : (float) $r->principal_applied,
                'interest_applied' => $voided ? 0.0 : (float) $r->interest_applied,
                'penalty_applied' => $voided ? 0.0 : (float) $r->penalty_applied,
                'build_up_applied' => $voided ? 0.0 : (float) ($row['scb'] ?? 0),
                'overpayment_applied' => $voided ? 0.0 : max(0, $centavosOf($r->overpayment) - $centavosOf($row['scb'] ?? 0)) / 100,
                ...($voided ? $balances(0, 0) : $balances($centavosOf($r->principal_applied), $centavosOf($r->insurance_applied))),
            ];
        };

        // A registered existing loan's past payment (plan §6.1): money paid
        // before Lendy, on its own date, with its method, reference and
        // parts, and no Lendy receipt.
        $historicalLine = function (array $row) use ($centavosOf, $balances): array {
            $parts = [
                'principal' => $centavosOf($row['principal']),
                'interest' => $centavosOf($row['interest']),
                'penalty' => $centavosOf($row['penalty']),
                'insurance' => $centavosOf($row['insurance']),
            ];

            return [
                'type' => 'historical_payment',
                'kind' => $row['kind'],
                'historical' => true,
                'voided' => false,
                'date' => $row['date'],
                'receipt_number' => null,
                'payment_method' => $row['payment_method_label'],
                'reference_number' => $row['reference_number'],
                'description' => $row['description'],
                'particulars' => $row['description'],
                'amount_paid' => $row['amount_paid'],
                'debit' => null,
                'credit' => array_sum($parts) / 100,
                'insurance_applied' => $parts['insurance'] / 100,
                'principal_applied' => $parts['principal'] / 100,
                'interest_applied' => $parts['interest'] / 100,
                'penalty_applied' => $parts['penalty'] / 100,
                // On a build-up loan the excess is its recorded build-up.
                'build_up_applied' => (float) ($row['scb'] ?? 0),
                'overpayment_applied' => $row['overpayment'],
                ...$balances($parts['principal'], $parts['insurance']),
            ];
        };

        $ledgerLine = function (array $row) use ($centavosOf, $balances): array {
            $principal = -$centavosOf($row['principal']);
            $interest = -$centavosOf($row['interest']);
            $penalty = -$centavosOf($row['penalty']);
            // Only a registered loan's premium reconciliation moves the
            // premium on a line that isn't a payment.
            $premium = $row['kind'] === 'reconciliation_adjustment' ? -$centavosOf($row['insurance']) : 0;
            $lowered = $principal + $interest + $penalty + $premium;

            return [
                // What an imported loan was paid before the import is money
                // paid, with no receipt: its own type, so the screen shows its
                // parts, which add up to its credit.
                'type' => match (true) {
                    $row['kind'] === 'release' => 'release',
                    in_array($row['kind'], ['penalty_charge', 'historical_penalty', 'extension_charge'], true) => 'charge',
                    $row['description'] === LoanLedgerService::PAID_BEFORE_IMPORT => 'paid_before_import',
                    default => 'adjustment',
                },
                'kind' => $row['kind'],
                'voided' => false,
                'date' => $row['date'],
                'receipt_number' => null,
                'payment_method' => null,
                'reference_number' => null,
                'description' => $row['description'],
                'particulars' => $row['description'],
                'amount_paid' => 0.0,
                'debit' => $lowered < 0 ? -$lowered / 100 : null,
                'credit' => $lowered > 0 ? $lowered / 100 : null,
                'insurance_applied' => $premium / 100,
                'principal_applied' => $principal / 100,
                'interest_applied' => $interest / 100,
                'penalty_applied' => $penalty / 100,
                'build_up_applied' => 0.0,
                'overpayment_applied' => 0.0,
                ...$balances($principal, $premium),
            ];
        };

        $premiumAtOrigin = max(0, $centavosOf($loan->insurance_remaining_balance))
            + $repayments->where('status', 'posted')->sum(fn (Repayment $r): int => $centavosOf($r->insurance_applied))
            + PaidBeforeLendy::forLoan($loan)['insurance'] - $this->reconciledPremium($loan);

        $premiumLine = fn (array $release): array => [
            'type' => 'charge',
            'kind' => 'insurance_debit',
            'voided' => false,
            'date' => $release['date'],
            'receipt_number' => null,
            'payment_method' => null,
            'reference_number' => null,
            'description' => 'Insurance premium owed',
            'particulars' => 'Insurance premium owed',
            'amount_paid' => 0.0,
            'debit' => $premiumAtOrigin / 100,
            'credit' => null,
            'insurance_applied' => -$premiumAtOrigin / 100,
            'principal_applied' => 0.0,
            'interest_applied' => 0.0,
            'penalty_applied' => 0.0,
            'build_up_applied' => 0.0,
            'overpayment_applied' => 0.0,
            // `running_balance` already opens with the premium.
            ...$balances(0, 0),
        ];

        $unlisted = $repayments->keyBy('id');
        $lines = [];

        foreach ($rows as $row) {
            if ($row['kind'] === 'void') {
                continue;
            }

            if ($row['kind'] === 'historical_payment') {
                $lines[] = $historicalLine($row);
            } elseif ($row['repayment_id'] === null) {
                $lines[] = $ledgerLine($row);

                if ($row['kind'] === 'release' && $premiumAtOrigin > 0) {
                    $lines[] = $premiumLine($row);
                }
            } elseif ($unlisted->has($row['repayment_id'])) {
                $lines[] = $paymentLine($unlisted->pull($row['repayment_id']), $row);
            }
        }

        // A loan with no release date has no Ledger rows.
        foreach ($unlisted as $repayment) {
            $lines[] = $paymentLine($repayment, null);
        }

        return $lines;
    }

    /**
     * The premium a registered existing loan's reconciliation added to what
     * it owed (negative when it took some off), in centavos; 0 on any other
     * loan.
     */
    private function reconciledPremium(Loan $loan): int
    {
        return app(LoanLedgerService::class)->registrationHistory($loan)['reconciled']['insurance'] ?? 0;
    }

    /**
     * The money received, by what it went to, added up from the statement's
     * posted payment lines in whole centavos. What was paid before Lendy
     * (PaidBeforeLendy: an imported loan's file, or a registered existing
     * loan's past payments) is added to the parts it went to, so they still
     * add up to Total Paid.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array{principal: int, interest: int, penalty: int, insurance: int, overpayment: int, total: int}  $paidBeforeImport
     * @return array{principal_paid: float, interest_paid: float, penalty_paid: float, insurance_paid: float, build_up_paid: float, overpayment_paid: float}
     */
    private function statementPaidParts(array $lines, array $paidBeforeImport): array
    {
        $payments = array_filter($lines, fn (array $line): bool => $line['type'] === 'payment' && ! $line['voided']);
        $parts = [];

        foreach ([
            'principal_paid' => ['principal_applied', 'principal'],
            'interest_paid' => ['interest_applied', 'interest'],
            'penalty_paid' => ['penalty_applied', 'penalty'],
            'insurance_paid' => ['insurance_applied', 'insurance'],
            'build_up_paid' => ['build_up_applied', 'build_up'],
            'overpayment_paid' => ['overpayment_applied', 'overpayment'],
        ] as $part => [$column, $beforeImport]) {
            $centavos = LoanService::toCentavos(self::sumOfFigures(array_column($payments, $column)))
                + ($beforeImport === null ? 0 : $paidBeforeImport[$beforeImport]);
            $parts[$part] = $centavos / 100;
        }

        return $parts;
    }

    /**
     * What each extension did to the schedule, for a reader who sees a period
     * closed or the numbers jump: a note per row an extension closed or added,
     * and one line for the whole statement. A period with nothing collected on
     * it was deleted, so its number is found in the gap before the new period.
     *
     * @return array{rows: array<int, string>, note: string|null}
     */
    private function extensionNotes(Loan $loan): array
    {
        $extensions = $loan->adjustments()
            ->where('adjustment_type', 'extension')
            ->where('status', 'applied')
            ->reorder('applied_at')
            ->orderBy('id')
            ->get();

        if ($extensions->isEmpty()) {
            return ['rows' => [], 'note' => null];
        }

        $schedules = $loan->amortizationSchedules->sortBy('period_number')->values();

        // Each extension's new period. One a later extension deleted has no row,
        // and is the period before that extension's: each takes the next number.
        $newRows = $extensions->map(fn ($extension) => $schedules->first(fn ($s): bool => $s->closed_by_adjustment_id !== $extension->id
            && $s->due_date->toDateString() === ($extension->new_values['new_due_date'] ?? null)))->values();
        $newPeriods = $newRows->map(fn ($row): ?int => $row === null ? null : (int) $row->period_number)->all();

        for ($i = count($newPeriods) - 2; $i >= 0; $i--) {
            $newPeriods[$i] ??= $newPeriods[$i + 1] === null ? null : $newPeriods[$i + 1] - 1;
        }

        $rows = [];
        $sentences = [];

        foreach ($extensions->values() as $i => $extension) {
            $closed = $schedules->where('closed_by_adjustment_id', $extension->id);
            $newPeriod = $newPeriods[$i];
            $new = $newRows[$i];

            // The periods it replaced: those it closed, and those it deleted,
            // which never reach back past the previous extension's new period.
            $replaced = $closed->pluck('period_number')->map(fn ($n): int => (int) $n);

            if ($newPeriod !== null) {
                $kept = $schedules->last(fn ($s): bool => $s->period_number < $newPeriod && $s->closed_by_adjustment_id !== $extension->id);
                $first = max(((int) $kept?->period_number) + 1, ($i > 0 ? $newPeriods[$i - 1] : null) ?? 1);

                for ($number = $first; $number < $newPeriod; $number++) {
                    $replaced->push($number);
                }
            }

            $replaced = $replaced->unique()->sort()->values();

            $how = trim("extension {$extension->adjustment_number}")
                .($extension->applied_at === null ? '' : ' on '.$extension->applied_at->format('M j, Y'));

            foreach ($closed as $row) {
                $rows[$row->id] = ($newPeriod === null ? "Replaced: {$how}." : "Replaced by period {$newPeriod}: {$how}.")
                    .' Closed at what was collected on it.';
            }

            if ($new !== null && $replaced->isNotEmpty()) {
                $rows[$new->id] = 'Replaces '.self::periodsNamed($replaced->all()).": {$how}.";
            }

            if ($replaced->isNotEmpty()) {
                $sentences[] = ucfirst(self::periodsNamed($replaced->all()))
                    .($replaced->count() === 1 ? ' was' : ' were')
                    .' replaced'.($newPeriod === null ? '' : " by period {$newPeriod}").": {$how}.";
            }
        }

        return ['rows' => $rows, 'note' => $sentences === [] ? null : implode(' ', $sentences)];
    }

    /**
     * "period 2", or "periods 2 and 3".
     *
     * @param  list<int>  $numbers
     */
    private static function periodsNamed(array $numbers): string
    {
        return (count($numbers) === 1 ? 'period ' : 'periods ').collect($numbers)->join(', ', ' and ');
    }

    private static function joinedNotes(?string ...$notes): ?string
    {
        $present = array_filter($notes, fn (?string $note): bool => $note !== null && $note !== '');

        return $present === [] ? null : implode(' ', $present);
    }

    private static function frequencyLabel(?string $frequency): ?string
    {
        return match ($frequency) {
            null, '' => null,
            'semi_monthly' => 'Semi-Monthly',
            'bi_weekly' => 'Bi-Weekly',
            default => ucwords(str_replace('_', ' ', $frequency)),
        };
    }

    private static function interestTypeLabel(?string $method): ?string
    {
        return $method === null || $method === '' ? null : ucwords(str_replace('_', ' ', $method));
    }

    /** "6 months", "1 month", "45 days"; null when the loan has no term. */
    private static function termLabel(Loan $loan): ?string
    {
        if ($loan->term === null) {
            return null;
        }

        $term = (int) $loan->term;
        $unit = $loan->term_unit?->value ?? 'months';

        return $term.' '.($term === 1 ? rtrim($unit, 's') : $unit);
    }

    /**
     * "3.0% per month", "2.75% per month": every decimal the rate has, never
     * rounded, with at least one.
     */
    private static function rateLabel(Loan $loan): ?string
    {
        if ($loan->interest_rate === null) {
            return null;
        }

        $rate = rtrim(number_format((float) $loan->interest_rate, 4, '.', ''), '0');
        $rate = str_ends_with($rate, '.') ? $rate.'0' : $rate;

        $per = match ($loan->interest_rate_frequency?->value) {
            'daily' => 'per day',
            'weekly' => 'per week',
            'bi_weekly' => 'per 2 weeks',
            'semi_monthly' => 'per half month',
            'annual' => 'per year',
            default => 'per month',
        };

        return "{$rate}% {$per}";
    }

    /**
     * The statement's Status line. "Past Due" when a released or ongoing loan
     * has a Past Due amount, the same loans LoanResource's `display_status`
     * covers, otherwise the app's label: a defaulted loan keeps reading
     * "Defaulted".
     */
    private static function statementStatusLabel(Loan $loan, int $overdueCentavos): string
    {
        if ($overdueCentavos > 0 && in_array($loan->status, Loan::ACTIVE_STATUSES, true)) {
            return 'Past Due';
        }

        return self::LOAN_STATUS_LABELS[$loan->status] ?? ucwords(str_replace('_', ' ', $loan->status));
    }

    /**
     * The note beside a schedule an applied adjustment rewrote, naming each
     * one and its day; null when none has.
     */
    private function scheduleNote(Loan $loan): ?string
    {
        $adjustments = $loan->adjustments()
            ->where('status', 'applied')
            ->whereIn('adjustment_type', array_keys(self::SCHEDULE_RESTATING_ADJUSTMENTS))
            ->reorder('applied_at')
            ->orderBy('id')
            ->get(['adjustment_type', 'adjustment_number', 'applied_at']);

        if ($adjustments->isEmpty()) {
            return null;
        }

        $named = $adjustments->map(fn ($adjustment): string => trim(sprintf(
            '%s %s%s',
            self::SCHEDULE_RESTATING_ADJUSTMENTS[$adjustment->adjustment_type],
            $adjustment->adjustment_number,
            $adjustment->applied_at === null ? '' : ' on '.$adjustment->applied_at->format('M j, Y'),
        )));

        return 'This schedule was restated by '.$named->join(', ', ' and ').'.';
    }

    /**
     * A repayment's `method` as the statement prints it.
     */
    public static function paymentMethodLabel(?string $method): ?string
    {
        if ($method === null || $method === '') {
            return null;
        }

        return match ($method) {
            'cash' => 'Cash',
            'gcash' => 'GCash',
            'maya' => 'Maya',
            'bank_transfer' => 'Bank Transfer',
            'online' => 'Online',
            'auto_pay' => 'Auto-pay',
            default => ucwords(str_replace('_', ' ', $method)),
        };
    }

    public function subsidiaryLedger(Borrower $borrower, array $filters = []): array
    {
        $loans = $borrower->loans()
            ->with('loanProduct', 'amortizationSchedules', 'repayments')
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            // A member's loan booked in a branch the caller can't see is left
            // out, as GET /loans/{id} answers 404 for it.
            ->tap(self::inBranches(self::branchScope($filters), 'loans.branch_id'))
            ->get();

        // The Past Due Loans report's per-loan figure: what the late periods
        // (unpaid and past grace) still owe, GET /loans/{id}/summary
        // `overdue_amount`. One grouped query for every loan.
        $figures = app(LoanListTotals::class)->byLoan($loans->modelKeys());

        $loanSummaries = $loans->map(function ($loan) use ($filters, $figures) {
            $repayments = $loan->repayments->where('status', 'posted');

            if (! empty($filters['date_from'])) {
                $repayments = $repayments->where('payment_date', '>=', Carbon::parse($filters['date_from']));
            }
            if (! empty($filters['date_to'])) {
                $repayments = $repayments->where('payment_date', '<=', Carbon::parse($filters['date_to']));
            }

            // What an imported loan's file says was paid before the import
            // (PaidBeforeLendy) counts on the day the loan's Ledger dates it,
            // the release, so a range after the import leaves it out.
            // A registered existing loan's past payments count each on its
            // own date, as its Ledger dates them.
            $paidBeforeImport = PaidBeforeLendy::totalBetween(
                $loan,
                empty($filters['date_from']) ? null : Carbon::parse($filters['date_from'])->toDateString(),
                empty($filters['date_to']) ? null : Carbon::parse($filters['date_to'])->toDateString(),
                $loan->amortizationSchedules,
                $loan->repayments,
            );

            // Loan::owedCentavos(), the rule GET /loans/{id}/summary and
            // LoanResource state, so the figures agree to the centavo.
            $owed = $loan->owedCentavos($loan->amortizationSchedules);

            return [
                'loan_account_number' => $loan->loan_account_number,
                'display_number' => $loan->displayNumber(),
                'product_name' => $loan->loanProduct->name,
                'principal_amount' => (float) $loan->principal_amount,
                'released_at' => $loan->released_at?->toDateString(),
                'maturity_date' => $loan->maturity_date->toDateString(),
                'status' => $loan->status,
                // "Past Due" for a released or ongoing loan past grace, from
                // the periods loaded above; loans.status is unchanged.
                'display_status' => $loan->displayStatus(),
                // Total Paid: the receipts in the range, plus what was paid
                // before the import when the range holds the release.
                'total_paid' => ($repayments->sum(fn ($r) => LoanService::toCentavos((float) $r->amount_paid)) + $paidBeforeImport) / 100,
                'paid_before_import' => $paidBeforeImport / 100,
                // Deprecated alias, kept one release: unpaid principal plus
                // the premium owed, never interest or penalty.
                'outstanding_balance' => $loan->outstanding_balance,
                'total_outstanding' => $owed['total'] / 100,
                'outstanding_principal' => $owed['principal'] / 100,
                'overdue_amount' => $figures[$loan->id]['overdue_amount'] ?? 0.0,
                'payments_count' => $repayments->count(),
            ];
        })->values()->toArray();

        $totalPortfolio = $loans->sum(fn ($l) => (float) $l->principal_amount);
        $loansTotals = self::columnTotals($loanSummaries, [
            'principal_amount' => 'money',
            'total_paid' => 'money',
            'paid_before_import' => 'money',
            'payments_count' => 'count',
            'outstanding_balance' => 'money',
            'total_outstanding' => 'money',
            'outstanding_principal' => 'money',
            'overdue_amount' => 'money',
        ]);

        return [
            'borrower' => [
                'borrower_code' => $borrower->borrower_code,
                'full_name' => $borrower->full_name,
                'address' => $borrower->address,
                'contact_number' => $borrower->contact_number,
            ],
            'loans' => $loanSummaries,
            // The member ledger card's loans table, each column added up in
            // whole centavos, under the row keys of `loans`.
            'loans_totals' => $loansTotals,
            'totals' => [
                'total_loans' => $loans->count(),
                'total_portfolio' => round($totalPortfolio, 2),
                // The same figure under the name the ledger's Total Released
                // reads.
                'total_principal' => round($totalPortfolio, 2),
                'total_paid' => $loansTotals['total_paid'],
                // The part of `total_paid` paid before the loans were imported.
                'paid_before_import' => $loansTotals['paid_before_import'],
                // Everything the loans still owe: the rows' total_outstanding.
                'total_outstanding' => $loansTotals['total_outstanding'],
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    // ── List of Releases ─────────────────────────────────────────────────

    /**
     * The single filtered query behind both the Releases preview and its CSV
     * export, so the two can never drift apart.
     */
    public function releasesQuery(array $filters): Builder
    {
        return Loan::query()
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('released_at', '<', self::nextDayStart($d)))
            ->tap(self::inBranches(self::branchScope($filters), 'branch_id'))
            ->tap(LoanScope::fromFilters($filters)->loans())
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->latest('released_at')
            // Tiebreaker: loans released in the same batch share a timestamp,
            // and without a total order both paginated pages and chunked
            // exports can repeat or skip rows.
            ->orderByDesc('id');
    }

    public function listOfReleases(array $filters): LengthAwarePaginator
    {
        return $this->releasesQuery($filters)
            // `amortizationSchedules` is what makes outstanding_balance real —
            // without it every row serialised as 0. Their posted principal
            // payments and principal history let each row's amount due now
            // work its late penalty without a query per period.
            ->with('borrower', 'branch', 'loanProduct', 'amortizationSchedules.postedPrincipalPayments', 'amortizationSchedules.principalChanges')
            ->paginate($filters['per_page'] ?? 15);
    }

    /**
     * Totals over the WHOLE filtered set, not the page the client happened to
     * fetch — summing a capped page silently under-reports past that cap.
     *
     * @return array<string, float|int>
     */
    public function listOfReleasesTotals(array $filters): array
    {
        $base = $this->releasesQuery($filters)->reorder();

        $agg = (clone $base)->selectRaw('
            COUNT(*) as row_count,
            COALESCE(SUM(principal_amount), 0) as total_principal,
            COALESCE(SUM(net_proceeds), 0) as total_net_proceeds,
            COALESCE(SUM(insurance_remaining_balance), 0) as total_insurance_remaining
        ')->first();

        $remainingPrincipal = (float) DB::table('amortization_schedules')
            ->whereIn('loan_id', (clone $base)->select('loans.id'))
            ->selectRaw('COALESCE(SUM('.AmortizationSchedule::remainingPrincipalSql().'), 0) as balance')
            ->value('balance');

        $owed = app(LoanListTotals::class)->for(clone $base);

        return [
            'count' => (int) ($agg->row_count ?? 0),
            'total_principal' => round((float) ($agg->total_principal ?? 0), 2),
            'total_net_proceeds' => round((float) ($agg->total_net_proceeds ?? 0), 2),
            // Everything owed and the unpaid principal, as on the loan pages.
            'total_outstanding' => $owed['total_outstanding'],
            'outstanding_principal' => $owed['outstanding_principal'],
            // Deprecated alias: principal plus premium.
            'total_outstanding_balance' => round(
                $remainingPrincipal + (float) ($agg->total_insurance_remaining ?? 0),
                2,
            ),
        ];
    }

    // ── List of Repayments ───────────────────────────────────────────────

    /**
     * The single filtered query behind both the Repayments preview and its CSV
     * export.
     *
     * Defaults to posted payments: a voided receipt is not income, and neither
     * the reports page nor the export ever sent a status, so voided money was
     * being counted as collected.
     */
    public function repaymentsQuery(array $filters): Builder
    {
        return Repayment::query()
            ->where('status', $filters['status'] ?? 'posted')
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('payment_date', '>=', self::filterDay($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('payment_date', '<=', self::filterDay($d)))
            ->when($filters['loan_id'] ?? null, fn ($q, $l) => $q->where('loan_id', $l))
            ->tap(self::loanInBranches(self::branchScope($filters), LoanScope::fromFilters($filters)))
            ->tap(LoanScope::fromFilters($filters)->receipts())
            ->latest('payment_date')
            // `payment_date` is a DATE, so same-day receipts all tie — see the
            // note on releasesQuery().
            ->orderByDesc('id');
    }

    public function listOfRepayments(array $filters): LengthAwarePaginator
    {
        return $this->repaymentsQuery($filters)
            ->with('loan.borrower', 'loan.branch', 'receivedByUser', 'shareCapitalLedgerEntries')
            ->paginate($filters['per_page'] ?? 15);
    }

    /**
     * @return array<string, float|int>
     */
    public function listOfRepaymentsTotals(array $filters): array
    {
        $agg = $this->repaymentsQuery($filters)->reorder()->selectRaw('
            COUNT(*) as row_count,
            COALESCE(SUM(amount_paid), 0) as total_amount_paid,
            COALESCE(SUM(principal_applied), 0) as total_principal_applied,
            COALESCE(SUM(interest_applied), 0) as total_interest_applied,
            COALESCE(SUM(penalty_applied), 0) as total_penalty_applied,
            COALESCE(SUM(insurance_applied), 0) as total_insurance_applied
        ')->first();

        return [
            'count' => (int) ($agg->row_count ?? 0),
            'total_amount_paid' => round((float) ($agg->total_amount_paid ?? 0), 2),
            'total_principal_applied' => round((float) ($agg->total_principal_applied ?? 0), 2),
            'total_interest_applied' => round((float) ($agg->total_interest_applied ?? 0), 2),
            'total_penalty_applied' => round((float) ($agg->total_penalty_applied ?? 0), 2),
            'total_insurance_applied' => round((float) ($agg->total_insurance_applied ?? 0), 2),
        ];
    }

    // ── List of Due / Past Due ───────────────────────────────────────────

    /**
     * The single filtered query behind both the Due/Past Due preview and its
     * CSV export.
     *
     * Preview and export used to build their own queries with different loan
     * statuses and different cutoffs (`Carbon::today()` vs `now()`), so the CSV
     * a manager downloaded did not match the screen they downloaded it from.
     *
     * This asks what is DUE. It deliberately does NOT apply
     * AmortizationSchedule::pastGraceSql(), and that is not an oversight —
     * grace was reviewed here and rejected.
     *
     * Grace governs when a borrower is penalised and when they are called late;
     * it does not change whether the money is owed. Every loan product carries
     * some grace, so filtering this list on `due_date + grace < today` would
     * empty the entire "Due" half of a report named "Due / Past Due" and hide
     * the current period's receivables from collections. The report already
     * draws that line itself: a row due today is listed with `days_overdue` 0,
     * which is what test_schedule_due_today_is_due_but_not_overdue() pins.
     *
     * Loan::scopePastDue() asks the other question — what is LATE — and does
     * apply grace. The two are meant to differ, and the loans screen's Past Due
     * tab being the smaller set is the intended result. If lateness ever needs
     * to be visible HERE, it belongs in the row payload as a grace-aware
     * `days_overdue` in ReportController, not as a membership filter that
     * deletes rows.
     *
     * All three date bounds are plain comparisons rather than whereDate().
     * `due_date` is a DATE column with no time component to strip, so DATE() is
     * a no-op that only wraps the column and makes it useless as an index range
     * bound — the same reasoning already written into LoanController::index()
     * for `date_from`/`date_to`. This query has no `loan_id` equality to lead
     * with, so the due_date range is the only leg an index can serve.
     *
     * `past_due_only` (decision 2b, 2026-11-02) is the one opt-in exception:
     * the Past Due Loans page asks for LATE rows only, so with it the query
     * keeps just the periods past the due date AND the loan's grace
     * (AmortizationSchedule::pastGraceSql()), and the totals, built on this
     * query, follow it. Without it the report is unchanged.
     */
    public function duePastDueQuery(array $filters): Builder
    {
        $today = Carbon::today()->toDateString();

        $pastDueOnly = filter_var($filters['past_due_only'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return AmortizationSchedule::query()
            ->whereHas('loan', fn ($q) => $q
                ->whereIn('status', Loan::COLLECTIBLE_STATUSES)
                ->when($pastDueOnly, fn ($lq) => $lq->whereRaw(AmortizationSchedule::pastGraceSql(), [$today])))
            ->whereIn('status', AmortizationSchedule::UNPAID_STATUSES)
            ->where('due_date', '<=', $today)
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('due_date', '>=', $d))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('due_date', '<=', $d))
            ->tap(self::loanInBranches(self::branchScope($filters)))
            ->orderBy('due_date')
            ->orderBy('id');
    }

    public function listOfDuePastDue(array $filters): LengthAwarePaginator
    {
        return $this->duePastDueQuery($filters)
            ->with('loan.borrower', 'loan.branch')
            ->paginate($filters['per_page'] ?? 15);
    }

    /**
     * The loan-level figures each Due/Past Due row carries, for the loans on
     * one page, keyed by loan id: two grouped queries for the page, whatever
     * its size, so a loan with several rows shows the same figures on each.
     *
     * - `loan_total_outstanding`: everything the loan owes, GET /loans
     *   `total_outstanding`.
     * - `loan_past_due_amount`: what its late periods (unpaid and past grace)
     *   still owe, GET /loans/{id}/summary `overdue_amount`.
     * - `loan_last_payment_date`: the latest posted repayment's
     *   `payment_date`; voided payments don't count. Null when there is none.
     *
     * @param  array<int, int>  $loanIds
     * @return array<int, array{loan_total_outstanding: float|null, loan_past_due_amount: float|null, loan_last_payment_date: string|null}>
     */
    public function duePastDueLoanFigures(array $loanIds): array
    {
        $loanIds = array_values(array_unique($loanIds));
        if ($loanIds === []) {
            return [];
        }

        $owed = app(LoanListTotals::class)->byLoan($loanIds);

        $lastPaid = Repayment::query()
            ->whereIn('loan_id', $loanIds)
            ->where('status', 'posted')
            ->groupBy('loan_id')
            ->selectRaw('loan_id, MAX(payment_date) as last_payment_date')
            ->pluck('last_payment_date', 'loan_id');

        $figures = [];
        foreach ($loanIds as $loanId) {
            $last = $lastPaid[$loanId] ?? null;

            $figures[$loanId] = [
                'loan_total_outstanding' => $owed[$loanId]['total_outstanding'] ?? null,
                'loan_past_due_amount' => $owed[$loanId]['overdue_amount'] ?? null,
                'loan_last_payment_date' => $last === null ? null : Carbon::parse($last)->toDateString(),
            ];
        }

        return $figures;
    }

    /**
     * The totals block under the Due/Past Due list.
     *
     * Membership is duePastDueQuery()'s — what is OWED, grace ignored, see the
     * docblock there. `overdue_count` is the one figure in here that asserts
     * LATENESS rather than debt, so it is the one that honours grace.
     *
     * The contract it owes the row payload: `overdue_count` is exactly the
     * number of rows in the same result set whose `days_overdue` is greater
     * than zero. Both sides decide "is this row late?" with
     * AmortizationSchedule::pastGraceSql() / pastGraceCutoff(), so a report
     * cannot show a page of rows all reading 0 days overdue above a totals
     * block claiming several are late, or the reverse.
     *
     * `total_due` includes penalty, as the Statement's schedule does, and
     * `total_paid` includes penalty paid, so `total_due` less `total_paid` is
     * `total_balance`, as on each row.
     *
     * Nothing else in here implies lateness. The principal/interest/due/balance
     * sums are amounts owed, which grace does not move. `total_penalty` sums
     * the stored `penalty_amount`, which RepaymentService::applyPenalties() now
     * leaves at 0 through the grace window — so it follows this definition
     * automatically, through the data, and must not be filtered here as well or
     * the same rule would be applied twice.
     *
     * There is no PAR figure or aging bucket in this block; those live in
     * agingReport() and loanBalanceSummary(), and both deliberately still
     * measure from the bare due date. See the comments there.
     *
     * `total_outstanding` and `past_due_amount` are loan-level, not per row:
     * LoanListTotals over the distinct loans the filter matches, so a loan
     * with three listed periods is counted once, and each equals the rows'
     * `loan_total_outstanding` / `loan_past_due_amount` summed per loan.
     *
     * @return array<string, float|int>
     */
    public function listOfDuePastDueTotals(array $filters): array
    {
        $base = $this->duePastDueQuery($filters)->reorder();

        $agg = (clone $base)->selectRaw('
            COUNT(*) as row_count,
            COALESCE(SUM(principal_due), 0) as total_principal_due,
            COALESCE(SUM(interest_due), 0) as total_interest_due,
            COALESCE(SUM(penalty_amount), 0) as total_penalty,
            COALESCE(SUM(total_due + COALESCE(penalty_amount, 0)), 0) as total_due,
            COALESCE(SUM(principal_paid + interest_paid + penalty_paid), 0) as total_paid,
            COALESCE(SUM('.AmortizationSchedule::remainingTotalSql().'), 0) as total_balance
        ')->first();

        // Late, not merely due: past the due date AND past the loan's grace
        // period. The comparison needs `loans` in scope, which inside a
        // whereHas('loan') it has — `loans` is the subquery's own table and
        // `amortization_schedules` is the correlated outer reference.
        $overdueCount = (clone $base)
            ->whereHas('loan', fn ($q) => $q->whereRaw(
                AmortizationSchedule::pastGraceSql(),
                [Carbon::today()->toDateString()],
            ))
            ->count();

        // Loan-level money, each loan once however many of its rows match:
        // the rows' `loan_total_outstanding` and `loan_past_due_amount`
        // summed over the distinct loans in the filter.
        $loans = app(LoanListTotals::class)->for(
            Loan::query()->whereIn('loans.id', (clone $base)->select('amortization_schedules.loan_id')),
        );

        return [
            'count' => (int) ($agg->row_count ?? 0),
            'overdue_count' => $overdueCount,
            'total_principal_due' => round((float) ($agg->total_principal_due ?? 0), 2),
            'total_interest_due' => round((float) ($agg->total_interest_due ?? 0), 2),
            'total_penalty' => round((float) ($agg->total_penalty ?? 0), 2),
            'total_due' => round((float) ($agg->total_due ?? 0), 2),
            // The rows' Paid column: principal, interest and penalty paid, the
            // parts `total_due` is made of.
            'total_paid' => round((float) ($agg->total_paid ?? 0), 2),
            'total_balance' => round((float) ($agg->total_balance ?? 0), 2),
            'total_outstanding' => $loans['total_outstanding'],
            'past_due_amount' => $loans['overdue_amount'],
        ];
    }

    // ── Loan Balance Summary ─────────────────────────────────────────────

    public function loanBalanceSummary(array $filters): array
    {
        $today = Carbon::today()->toDateString();
        $scope = LoanScope::fromFilters($filters);

        $query = Loan::query()
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches(self::branchScope($filters), 'branch_id'))
            ->tap($scope->loans())
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('released_at', '<', self::nextDayStart($d)));

        // PAR, the outstanding breakdown and `overdue` cover the collectible
        // loans of the same filters (one basis, Arvin 2026-11-19), as the daily snapshots,
        // the aging and CDA do: a completed or restructured loan with a period
        // still marked unpaid is in none of them. So the breakdown adds up to
        // `total_outstanding`, and PAR's denominator is `outstanding_principal`.
        $collectibleQuery = (clone $query)->whereIn('loans.status', Loan::COLLECTIBLE_STATUSES);

        $scheduleAgg = DB::table('amortization_schedules')
            ->whereIn('loan_id', (clone $collectibleQuery)->select('loans.id'))
            ->selectRaw('
                COALESCE(SUM('.AmortizationSchedule::remainingPrincipalSql().'), 0) as outstanding_principal,
                COALESCE(SUM('.AmortizationSchedule::remainingInterestSql().'), 0) as outstanding_interest,
                COALESCE(SUM('.AmortizationSchedule::remainingPenaltySql().'), 0) as outstanding_penalty
            ')
            ->first();

        // Everything owed and the unpaid principal, by the loan pages' rule, on
        // the collectible loans: the Dashboard's Total Portfolio reads the same.
        $collectible = app(PortfolioOutstanding::class)->totals(
            self::branchScope($filters),
            filled($filters['date_from'] ?? null) ? self::dayStart($filters['date_from']) : null,
            filled($filters['date_to'] ?? null) ? self::nextDayStart($filters['date_to']) : null,
            $scope,
        );

        // Past due is as of today over the whole book: release dates never
        // narrow it (product and officer do), so unfiltered it is the Past Due
        // Loans page's figure.
        $pastDue = filled($filters['date_from'] ?? null) || filled($filters['date_to'] ?? null)
            ? app(PortfolioOutstanding::class)->totals(self::branchScope($filters), null, null, $scope)
            : $collectible;

        // Also from the bare due date, on the same collectible loans as PAR.
        // This block feeds the balance summary's `overdue` figures alongside
        // the PAR ratio below and is read with them, so the two must be struck
        // the same way. See the note on overdueScheduleQuery() for why that is
        // the due date and not grace.
        $overdueAgg = DB::table('amortization_schedules')
            ->whereIn('loan_id', (clone $collectibleQuery)->select('loans.id'))
            ->whereIn('status', AmortizationSchedule::UNPAID_STATUSES)
            ->where('due_date', '<', $today)
            ->selectRaw('
                COALESCE(SUM('.AmortizationSchedule::remainingPrincipalSql().'), 0) as overdue_principal,
                COALESCE(SUM('.AmortizationSchedule::remainingInterestSql().'), 0) as overdue_interest,
                COALESCE(SUM('.AmortizationSchedule::remainingPenaltySql().'), 0) as overdue_penalty,
                COUNT(DISTINCT loan_id) as overdue_loan_count
            ')
            ->first();

        $portfolio = (clone $query)
            ->selectRaw('
                COUNT(*) as loan_count,
                COALESCE(SUM(principal_amount), 0) as total_released
            ')
            ->first();

        // The premium owed, by LoanListTotals' rule (never below zero), on the
        // same collectible loans as `total_outstanding`.
        $insuranceRemaining = round((float) (clone $collectibleQuery)
            ->selectRaw('COALESCE(SUM(GREATEST(loans.insurance_remaining_balance, 0)), 0) as insurance_remaining')
            ->value('insurance_remaining'), 2);

        $activeLoans = (clone $query)->whereIn('status', ['released', 'ongoing'])->count();

        // Portfolio at Risk 1, 30, 60 and 90 (PortfolioRisk) over the
        // collectible loans: the unpaid principal of every loan whose oldest unpaid period
        // is more than n days past due, over their unpaid principal. The
        // numerator is the loan's WHOLE remaining principal, not just the late
        // instalment; that is what makes it "at risk". From the due date, grace
        // deliberately ignored — PAR is a prudential ratio struck the same way
        // everywhere it is reported. Same reasoning as the aging buckets in
        // overdueScheduleQuery(); see the comment there, and do not make one
        // grace-aware without the other. PAR 30 is `at_risk_amount` and
        // `par_ratio`, unchanged.
        $risk = app(PortfolioRisk::class)->par($collectibleQuery);
        $par30 = $risk['par_'.self::PAR_THRESHOLD_DAYS];

        // Aging by loan over the collectible loans of the same scope and
        // release dates, so its principal adds up to `outstanding_principal`.
        $agingByLoan = app(PortfolioRisk::class)->agingByLoan(
            Loan::query()
                ->tap($scope->loans())
                ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '>=', self::dayStart($d)))
                ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '<', self::nextDayStart($d))),
            self::branchScope($filters),
        );

        $outstandingPrincipal = round((float) ($scheduleAgg->outstanding_principal ?? 0), 2);
        $outstandingBalance = round($outstandingPrincipal + $insuranceRemaining, 2);
        $outstanding = [
            'principal' => $outstandingPrincipal,
            'interest' => round((float) ($scheduleAgg->outstanding_interest ?? 0), 2),
            'penalty' => round((float) ($scheduleAgg->outstanding_penalty ?? 0), 2),
        ];
        $overdue = [
            'principal' => round((float) ($overdueAgg->overdue_principal ?? 0), 2),
            'interest' => round((float) ($overdueAgg->overdue_interest ?? 0), 2),
            'penalty' => round((float) ($overdueAgg->overdue_penalty ?? 0), 2),
        ];
        $byBranch = $this->balanceSummaryByBranch($filters);

        return [
            'portfolio' => [
                'loan_count' => (int) ($portfolio->loan_count ?? 0),
                'active_loan_count' => $activeLoans,
                'total_released' => round((float) ($portfolio->total_released ?? 0), 2),
            ],
            // Flat mirrors of the figures the dashboard shows as headline KPIs,
            // so the client is not left deriving them from the nested blocks.
            'active_loans' => $activeLoans,
            // Everything owed (principal, interest, penalty, premium) and the
            // unpaid principal, as on the loan pages.
            'total_outstanding' => $collectible['total_outstanding'],
            'outstanding_principal' => $collectible['outstanding_principal'],
            // Deprecated alias, principal plus premium, on the collectible
            // loans, like the breakdown: read `total_outstanding` or
            // `outstanding_principal`.
            'outstanding_balance' => $outstandingBalance,
            'at_risk_amount' => $par30['amount'],
            // Whole percent, e.g. 12.5 means 12.5%.
            'par_ratio' => $par30['ratio'],
            'par_threshold_days' => self::PAR_THRESHOLD_DAYS,
            // PAR 1, 30, 60 and 90: `amount` (unpaid principal of the loans
            // more than n days past due, PAR 1 one day or more), `ratio` (whole
            // percent of the same loans' unpaid principal) and `loans`.
            'par_1' => $risk['par_1'],
            'par_30' => $risk['par_30'],
            'par_60' => $risk['par_60'],
            'par_90' => $risk['par_90'],
            // The PAR ratios' denominator: the unpaid principal of the
            // collectible loans, equal to `outstanding_principal` and
            // `outstanding.principal`.
            'par_portfolio_principal' => $risk['portfolio_principal'],
            // What the collectible loans' periods past their due date AND grace
            // still owe, and how many loans, as of today whatever the release
            // dates: unfiltered, the Past Due Loans page's figures
            // (GET /reports/due-past-due?past_due_only=1 `past_due_amount`).
            'past_due_amount' => $pastDue['overdue_amount'],
            'past_due_loan_count' => $pastDue['overdue_count'],
            'aging_by_loan' => $agingByLoan,
            // On the collectible loans: principal + interest + penalty +
            // insurance is `total_outstanding`. `total` is principal + interest
            // + penalty, the composition the three lines above it make up;
            // `balance` is the deprecated headline, principal + insurance.
            'outstanding' => [
                ...$outstanding,
                'insurance' => $insuranceRemaining,
                'balance' => $outstandingBalance,
                'total' => self::sumOfFigures($outstanding),
            ],
            'overdue' => [
                ...$overdue,
                'loan_count' => (int) ($overdueAgg->overdue_loan_count ?? 0),
                'total' => self::sumOfFigures($overdue),
            ],
            'by_branch' => $byBranch,
            'by_branch_totals' => self::columnTotals($byBranch, [
                'loan_count' => 'count',
                'total_released' => 'money',
                'total_outstanding' => 'money',
                'outstanding_principal' => 'money',
                'outstanding_balance' => 'money',
            ]),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * The members whose collectible loans have a period past its grace, as of
     * today: LoanListTotals::overdueByMember() over the loans
     * PortfolioOutstanding::totals() reads for the same branches, so the
     * total equals its `overdue_amount` and the members are the Past Due
     * Loans page's.
     *
     * @return array{member_count: int, loan_count: int, past_due_amount: string, members: list<array{borrower_id: int, name: string, code: string, past_due_amount: string, days_overdue: int, loan_count: int}>}
     */
    public function overdueMembers(array $filters): array
    {
        return app(LoanListTotals::class)->overdueByMember(
            Loan::query()
                ->whereIn('loans.status', Loan::COLLECTIBLE_STATUSES)
                ->tap(self::inBranches(self::branchScope($filters), 'loans.branch_id')),
        );
    }

    /**
     * Per-branch portfolio and outstanding balance in ONE grouped query.
     *
     * This used to run two extra queries per branch and — worse — ignored both
     * `branch_id` and the date filters when computing the balance, so a branch's
     * outstanding never reconciled with the `total_released` printed beside it.
     * The schedule aggregate is pre-grouped per loan in a derived table so the
     * join cannot multiply `principal_amount` by the number of schedules.
     *
     * Every active branch has a row, ₱0.00 when it has no loans (decision 5c),
     * see self::breakdownBranches().
     *
     * @return array<int, array<string, mixed>>
     */
    private function balanceSummaryByBranch(array $filters): array
    {
        $scheduleTotals = DB::table('amortization_schedules')
            ->groupBy('loan_id')
            ->selectRaw('loan_id,
                SUM('.AmortizationSchedule::remainingPrincipalSql().') as remaining_principal,
                SUM('.AmortizationSchedule::remainingTotalSql().') as remaining_total');

        $collectible = implode(', ', array_fill(0, count(Loan::COLLECTIBLE_STATUSES), '?'));
        $active = implode(', ', array_fill(0, count(Loan::ACTIVE_STATUSES), '?'));

        $branchIds = self::branchScope($filters);

        $rows = DB::table('loans')
            ->leftJoinSub($scheduleTotals, 'schedule_totals', 'schedule_totals.loan_id', '=', 'loans.id')
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches($branchIds, 'loans.branch_id'))
            ->tap(LoanScope::fromFilters($filters)->loans())
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '<', self::nextDayStart($d)))
            ->groupBy('loans.branch_id')
            ->selectRaw('
                loans.branch_id,
                COUNT(loans.id) as loan_count,
                COALESCE(SUM(loans.principal_amount), 0) as total_released,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN COALESCE(schedule_totals.remaining_principal, 0) + GREATEST(loans.insurance_remaining_balance, 0) END), 0) as outstanding_balance,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN schedule_totals.remaining_principal END), 0) as outstanding_principal,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN COALESCE(schedule_totals.remaining_total, 0) + GREATEST(loans.insurance_remaining_balance, 0) END), 0) as total_outstanding,
                COUNT(CASE WHEN loans.status IN ('.$active.') THEN 1 END) as active_loan_count
            ', [...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::ACTIVE_STATUSES])
            ->get()
            ->keyBy(fn ($row) => (int) $row->branch_id);

        return $this->breakdownBranches($branchIds, $rows->keys()->all())
            ->map(function (object $branch) use ($rows) {
                $row = $rows->get($branch->id);

                return [
                    'branch_id' => $branch->id,
                    'branch_name' => $branch->name,
                    'loan_count' => (int) ($row->loan_count ?? 0),
                    'total_released' => round((float) ($row->total_released ?? 0), 2),
                    'total_outstanding' => round((float) ($row->total_outstanding ?? 0), 2),
                    'outstanding_principal' => round((float) ($row->outstanding_principal ?? 0), 2),
                    // Deprecated alias: principal plus premium, on the
                    // collectible loans like the summary's.
                    'outstanding_balance' => round((float) ($row->outstanding_balance ?? 0), 2),
                    // Released plus ongoing, the headline `active_loans`
                    // counted per branch.
                    'active_loan_count' => (int) ($row->active_loan_count ?? 0),
                ];
            })->all();
    }

    /**
     * The branches a `by_branch` breakdown lists, by id (decision 5c,
     * 2026-11-02): every active branch, so a branch with no activity reads
     * ₱0.00 instead of vanishing, plus any inactive branch that does have
     * activity in the report, so the rows still add up to the report's
     * totals. Scoped to branches (a `branch_id` filter, or a caller without
     * `branches:view_all`), only those branches.
     *
     * @param  list<int>|null  $branchIds  self::branchScope()
     * @param  array<int, int>  $withActivity  ids of the branches the report found figures for
     * @return Collection<int, object{id: int, name: string}>
     */
    private function breakdownBranches(?array $branchIds, array $withActivity): Collection
    {
        return DB::table('branches')
            ->when(
                $branchIds !== null,
                fn ($q) => $q->whereIn('id', $branchIds),
                fn ($q) => $q->where(fn ($w) => $w->where('is_active', true)->orWhereIn('id', $withActivity)),
            )
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (object $branch) => (object) ['id' => (int) $branch->id, 'name' => $branch->name])
            ->values();
    }

    // ── Daily Collection ─────────────────────────────────────────────────

    /**
     * Collection against what fell due in the range, period by period, by the
     * dashboard's daily-dues rule (DashboardService::dailyDueItem()): a period
     * is `collected` once the principal and interest paid on it cover its
     * `total_due`, `partial` while some of it is paid, `pending` while none is.
     * Penalty paid never counts towards it, so a penalty-only payment leaves
     * the period pending, and since each period's collected amount is capped
     * at what it owes, the collection rate can never pass 100%. "Paid" is the
     * schedule's paid columns as they stand now.
     *
     * The money actually taken in the range is reported beside it, never mixed
     * in: `total_received` (every posted receipt less the insurance premium
     * it collected, the figure Cash Flow's repayment inflow less its
     * `insurance` line reconciles with) and `penalty_collected` (its penalty
     * part).
     */
    public function dailyCollection(array $filters): array
    {
        [$from, $to] = $this->resolveDateRange($filters);

        return [
            // `date` is the as-of (end) date, kept for callers that predate the
            // range filter.
            'date' => $to->toDateString(),
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            ...$this->periodCollection($from->toDateString(), $to->toDateString(), self::branchScope($filters)),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Daily Collection's figures, which are also Collection Efficiency's
     * overall figures, so the two reports can never disagree.
     *
     * @return array<string, mixed>
     */
    private function periodCollection(string $fromDate, string $toDate, ?array $branchIds, ?LoanScope $scope = null): array
    {
        $scope ??= LoanScope::none();

        $periods = $this->periodsDueQuery($fromDate, $toDate, $branchIds, $scope)
            ->selectRaw(self::periodFiguresSql())
            ->first();

        // Scoped exactly like the periods: releasedLoanScope()'s statuses,
        // branch, product and officer. The collector filter narrows these
        // receipts only.
        $receipts = Repayment::query()
            ->where('status', 'posted')
            ->whereBetween('payment_date', [$fromDate, $toDate])
            ->whereHas('loan', $this->releasedLoanScope($branchIds, $scope))
            ->tap($scope->receipts())
            ->toBase()
            // The insurance premium a payment collected first is not loan
            // collection: it is left out of the money taken in.
            ->selectRaw('COALESCE(SUM(amount_paid - insurance_applied), 0) as total_received, COALESCE(SUM(penalty_applied), 0) as penalty_collected, COUNT(CASE WHEN amount_paid - insurance_applied > 0 THEN 1 END) as payment_count')
            ->first();

        return [
            ...$this->collectionEfficiencyFigures((float) $periods->total_due, (float) $periods->total_collected),
            'collected_in_full' => round((float) $periods->collected_in_full, 2),
            'partially_collected' => round((float) $periods->partially_collected, 2),
            'counts' => [
                'collected' => (int) $periods->collected_count,
                'partial' => (int) $periods->partial_count,
                'pending' => (int) $periods->pending_count,
            ],
            'penalty_collected' => round((float) $receipts->penalty_collected, 2),
            'total_received' => round((float) $receipts->total_received, 2),
            // How many receipts `total_received` is made of: the same posted
            // payments, dated in the range, on the same loans, that added to
            // it (a receipt that only paid the insurance premium adds nothing).
            'payment_count' => (int) $receipts->payment_count,
        ];
    }

    /**
     * The periods falling due in the range on loans in releasedLoanScope()'s
     * statuses and branch. A period with nothing due (closed by an adjustment)
     * is not a due and is left out, and so is one a registered existing
     * loan's past payments paid in advance (self::LENDY_DUE_SQL).
     */
    private function periodsDueQuery(string $fromDate, string $toDate, ?array $branchIds, ?LoanScope $scope = null): QueryBuilder
    {
        return DB::table('amortization_schedules')
            ->join('loans', 'loans.id', '=', 'amortization_schedules.loan_id')
            ->tap(self::joinHistoricalPaid(...))
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->whereRaw(self::outsideRegisteredHistorySql())
            ->tap(self::inBranches($branchIds, 'loans.branch_id'))
            ->tap(($scope ?? LoanScope::none())->loans())
            ->whereBetween('amortization_schedules.due_date', [$fromDate, $toDate])
            ->whereRaw(self::LENDY_DUE_SQL.' > 0');
    }

    /**
     * What a period still asked of Lendy (principal and interest): its
     * `total_due` less what a registered existing loan's past payments paid on
     * it before Lendy, in advance. Over a query that ran joinHistoricalPaid().
     */
    public const LENDY_DUE_SQL = '(amortization_schedules.total_due - COALESCE(historical_paid.principal_interest, 0))';

    /**
     * A period's principal and interest paid through Lendy: its paid columns
     * less what the past payments paid on it. Over a query that ran
     * joinHistoricalPaid().
     */
    public const LENDY_PAID_SQL = '(amortization_schedules.principal_paid + amortization_schedules.interest_paid - COALESCE(historical_paid.principal_interest, 0))';

    /**
     * Left-joins, as `historical_paid`, what a registered existing loan's past
     * payments allocated to each period (Existing Loans plan §6.1): its
     * `principal_interest` and `penalty`, from each payment's stored
     * allocations. A past payment made in advance, on a period due on or
     * after the as-of date, sits in that period's paid columns but is no
     * collection of Lendy's, so collection figures by due date take it off
     * both what the period asked and what it collected. Every other loan has
     * no row, so its figures are unchanged. The query must join `loans`.
     */
    public static function joinHistoricalPaid(QueryBuilder $query): void
    {
        $allocations = DB::query()
            ->fromRaw("historical_payments AS hp, JSON_TABLE(hp.allocations, '$[*]' COLUMNS (
                period_number INT PATH '$.period_number',
                principal DECIMAL(15,2) PATH '$.principal' DEFAULT '0' ON EMPTY,
                interest DECIMAL(15,2) PATH '$.interest' DEFAULT '0' ON EMPTY,
                penalty DECIMAL(15,2) PATH '$.penalty' DEFAULT '0' ON EMPTY
            )) AS jt")
            // Only registered existing loans hold past payments; the outer
            // join reads no other loan's.
            ->whereIn('hp.loan_id', fn (QueryBuilder $loans) => $loans->select('id')->from('loans')
                ->where('registration_source', Loan::REGISTRATION_SOURCE_EXISTING_LOAN))
            ->groupBy('hp.loan_id', 'jt.period_number')
            ->selectRaw('hp.loan_id, jt.period_number, SUM(jt.principal + jt.interest) AS principal_interest, SUM(jt.penalty) AS penalty');

        $query->leftJoinSub($allocations, 'historical_paid', fn ($join) => $join
            ->on('historical_paid.loan_id', '=', 'amortization_schedules.loan_id')
            ->on('historical_paid.period_number', '=', 'amortization_schedules.period_number')
            ->where('loans.registration_source', '=', Loan::REGISTRATION_SOURCE_EXISTING_LOAN));
    }

    /**
     * SQL over `amortization_schedules` joined to `loans`: true unless the
     * period belongs to a registered existing loan's history, due before its
     * as-of date (Existing Loans plan §6.1, D2). Those periods were collected,
     * or missed, under the cooperative's old books: their paid columns hold
     * the past payments, which are no collection of Lendy's, so collection
     * figures by due date (Daily Collection, Collection Efficiency, the
     * dashboard's daily dues) leave them out, and registering a loan changes
     * none of them.
     */
    public static function outsideRegisteredHistorySql(): string
    {
        return "(`loans`.`registration_source` <> '".Loan::REGISTRATION_SOURCE_EXISTING_LOAN."' "
            .'OR `loans`.`imported_arrears_baseline` IS NULL '
            .'OR `amortization_schedules`.`due_date` >= `loans`.`imported_arrears_baseline`)';
    }

    /**
     * The per-period rule as SUMs over periodsDueQuery(), in exact DECIMAL
     * arithmetic: each period contributes its principal and interest paid,
     * capped at its `total_due`. A registered existing loan's past payments
     * made in advance count in neither (self::LENDY_DUE_SQL, LENDY_PAID_SQL).
     */
    private static function periodFiguresSql(): string
    {
        $due = self::LENDY_DUE_SQL;
        $paid = self::LENDY_PAID_SQL;

        return "
            COALESCE(SUM({$due}), 0) as total_due,
            COALESCE(SUM(LEAST({$paid}, {$due})), 0) as total_collected,
            COALESCE(SUM(CASE WHEN {$paid} >= {$due} THEN {$due} ELSE 0 END), 0) as collected_in_full,
            COALESCE(SUM(CASE WHEN {$paid} > 0 AND {$paid} < {$due} THEN {$paid} ELSE 0 END), 0) as partially_collected,
            COALESCE(SUM(CASE WHEN {$paid} >= {$due} THEN 1 ELSE 0 END), 0) as collected_count,
            COALESCE(SUM(CASE WHEN {$paid} > 0 AND {$paid} < {$due} THEN 1 ELSE 0 END), 0) as partial_count,
            COALESCE(SUM(CASE WHEN {$paid} <= 0 THEN 1 ELSE 0 END), 0) as pending_count
        ";
    }

    /**
     * Interest and penalty collected in the period, plus the fee income of the
     * loans released in it: processing, service and catalog fees. `branch_id`
     * and `loan_id` narrow every figure: the repayments through
     * incomeRepaymentsQuery(), the fees by the loan they were charged on. See
     * feeIncomeCentavosByLoan() for which fee figure each loan contributes.
     */
    public function incomeReport(array $filters): array
    {
        $query = $this->incomeRepaymentsQuery($filters);

        $interestIncome = round((float) (clone $query)->sum('interest_applied'), 2);
        $penaltyIncome = round((float) (clone $query)->sum('penalty_applied'), 2);
        $fees = $this->feeIncomeTotals($filters);

        return [
            'interest_income' => $interestIncome,
            'processing_fees' => $fees['processing'],
            'service_fee' => $fees['service'],
            'other_fees' => $fees['other'],
            'penalty_income' => $penaltyIncome,
            // The figures above, already rounded, added up: Total Income is what
            // a reader adds up from the report, never a centavo off it.
            'total' => round($interestIncome + $fees['processing'] + $fees['service'] + $fees['other'] + $penaltyIncome, 2),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Each kind of fee income in the period, in pesos: feeIncomeCentavosByLoan()
     * added up, so the Income report's cards equal its rows to the centavo.
     *
     * @return array{processing: float, service: float, other: float}
     */
    private function feeIncomeTotals(array $filters): array
    {
        $totals = ['processing' => 0, 'service' => 0, 'other' => 0];

        foreach ($this->feeIncomeCentavosByLoan($filters) as $fees) {
            foreach ($fees as $kind => $centavos) {
                $totals[$kind] += $centavos;
            }
        }

        return array_map(fn (int $centavos): float => $centavos / 100, $totals);
    }

    /**
     * The fee income of each loan released in the period, in whole centavos by
     * loan id, only for loans that have some.
     *
     * A loan's `deductions` is the record of what was withheld at release, so
     * each fee is the peso `amount` of the items of its kind. `amount` is pesos
     * in every writer (LoanService::createLoan(), LoanReleaseFeeService, a CSV
     * import); `original_value` is the rate for a percentage item and is never
     * read here.
     *
     * Each item counts where the release journal credits it, by its own rule
     * (PostingRules::deductionItemRole()):
     * - `processing`: 4030, an item whose name normalises to "processing fee"
     *   ("PROCESSING-FEE." too), and a hand-typed deduction with no recognised
     *   type (PostingRules::UNMAPPED_DEDUCTION_ROLE), such as "Inspection Fee";
     * - `service`: 4040 Service Fee Income;
     * - `other`: 4080 Other Fee Income, a catalog fee of no other type.
     * Taxes, notarial fees, insurance premium and share capital have roles of
     * their own and are never income. An imported loan (Loan::isImported()) posts
     * no journal, so a free-text item with no recognised type is not income on it.
     *
     * A loan with no record falls back, for its processing fee only, to the
     * product's rate × principal, rounded per loan to the centavo so the card
     * equals the rows: `deductions` NULL (SQL or JSON), or not a list of items,
     * or an empty list beside a non-zero `total_deductions`, which contradicts
     * itself. The rate itself is not rounded.
     *
     * @return array<int, array{processing: int, service: int, other: int}>
     */
    private function feeIncomeCentavosByLoan(array $filters): array
    {
        $releasedLoans = $this->loansReleasedInPeriod($filters);
        $none = ['processing' => 0, 'service' => 0, 'other' => 0];
        $fees = [];

        (clone $releasedLoans)
            ->join('loan_products', 'loans.loan_product_id', '=', 'loan_products.id')
            ->where(self::hasNoDeductionRecord())
            ->select('loans.id')
            ->selectRaw('ROUND(loan_products.processing_fee / 100 * loans.principal_amount, 2) as fee')
            ->get()
            ->each(function (object $loan) use (&$fees, $none): void {
                $fees[(int) $loan->id] = ['processing' => (int) round((float) $loan->fee * 100)] + $none;
            });

        (clone $releasedLoans)
            ->whereRaw(self::HAS_DEDUCTION_ITEMS_SQL)
            ->whereRaw('JSON_LENGTH(loans.deductions) > 0')
            ->select(['loans.id', 'loans.deductions', 'loans.external_loan_no', 'loans.imported_arrears_baseline'])
            ->lazyById(1000, 'loans.id', 'id')
            ->each(function (object $loan) use (&$fees, $none): void {
                $imported = $loan->external_loan_no !== null || $loan->imported_arrears_baseline !== null;

                foreach (json_decode($loan->deductions, true) as $item) {
                    if (! is_array($item) || ! is_string($item['name'] ?? null)) {
                        continue;
                    }

                    $role = PostingRules::deductionItemRole($item['name'], isset($item[LoanReleaseFeeService::ITEM_FEE_KEY]));

                    if ($role === null && $imported) {
                        continue;
                    }

                    $kind = match ($role ?? PostingRules::UNMAPPED_DEDUCTION_ROLE) {
                        PostingRules::UNMAPPED_DEDUCTION_ROLE => 'processing',
                        'service_fee_income' => 'service',
                        PostingRules::CATALOG_FEE_ROLE => 'other',
                        default => null,
                    };

                    if ($kind !== null) {
                        $fees[(int) $loan->id] ??= $none;
                        $fees[(int) $loan->id][$kind] += (int) round((float) ($item['amount'] ?? 0) * 100);
                    }
                }
            });

        return array_filter($fees, fn (array $loanFees): bool => array_sum($loanFees) > 0);
    }

    /**
     * The loans whose fee income counts in the period. A registered existing
     * loan's fees were withheld under the cooperative's old books (Existing
     * Loans plan §3.5, §6.1): never income here, as its past interest isn't.
     */
    private function loansReleasedInPeriod(array $filters): QueryBuilder
    {
        return DB::table('loans')
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->where('loans.registration_source', '!=', Loan::REGISTRATION_SOURCE_EXISTING_LOAN)
            ->tap(self::inBranches(self::branchScope($filters), 'loans.branch_id'))
            ->tap(LoanScope::fromFilters($filters)->loans())
            ->when($filters['loan_id'] ?? null, fn ($q, $l) => $q->where('loans.id', $l))
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '<', self::nextDayStart($d)));
    }

    /**
     * A loan with no record of what its release withheld: see
     * feeIncomeCentavosByLoan().
     */
    private static function hasNoDeductionRecord(): Closure
    {
        return fn ($q) => $q
            ->whereNull('loans.deductions')
            ->orWhereRaw('NOT ('.self::HAS_DEDUCTION_ITEMS_SQL.')')
            ->orWhereRaw('(JSON_LENGTH(loans.deductions) = 0 AND loans.total_deductions > 0)');
    }

    // ── Income by Loan Account ───────────────────────────────────────────

    /**
     * The repayments incomeReport() sums: posted, paid inside the period, on a
     * loan of the branch, and on the one loan when `loan_id` is given.
     *
     * Built on repaymentsQuery() so the Income report, Income by Loan and the
     * List of Repayments totals can never filter the same request differently.
     * `status` is pinned to posted because income is never a voided receipt.
     */
    private function incomeRepaymentsQuery(array $filters): Builder
    {
        return $this->repaymentsQuery(array_merge($filters, ['status' => 'posted']))
            ->reorder();
    }

    /**
     * The Income by Loan report for the period: one page of loans and the
     * totals over all of them.
     *
     * A loan is listed when a posted repayment fell in the period or any of
     * its fee income did. Its fees are the ones the Income report's cards count,
     * so `totals` and the rows added up equal GET /reports/income to the centavo.
     *
     * The fees of a recorded loan are matched by name in PHP
     * (feeIncomeCentavosByLoan()), so the rows are ranked here, not in SQL: by
     * `total_income` desc, then loan id, a total order so walking the pages
     * never repeats or skips a loan. Only the page's loans are loaded as models,
     * with their borrower. Each carries `payments`, `interest_income`,
     * `penalty_income`, `processing_fee`, `service_fee`, `other_fees` and
     * `total_income`.
     *
     * @return array{page: LengthAwarePaginator, totals: array{count: int, payments: int, interest_income: float, penalty_income: float, processing_fee: float, service_fee: float, other_fees: float, total_income: float}}
     */
    public function incomeByLoanReport(array $filters): array
    {
        $rows = [];

        $this->incomeRepaymentsQuery($filters)
            ->toBase()
            ->select('repayments.loan_id')
            ->selectRaw('COUNT(*) as payments')
            ->selectRaw('COALESCE(SUM(repayments.interest_applied), 0) as interest_income')
            ->selectRaw('COALESCE(SUM(repayments.penalty_applied), 0) as penalty_income')
            ->groupBy('repayments.loan_id')
            ->get()
            ->each(function (object $row) use (&$rows): void {
                $rows[(int) $row->loan_id] = [
                    'payments' => (int) $row->payments,
                    'interest' => (int) round((float) $row->interest_income * 100),
                    'penalty' => (int) round((float) $row->penalty_income * 100),
                    'processing' => 0,
                    'service' => 0,
                    'other' => 0,
                ];
            });

        foreach ($this->feeIncomeCentavosByLoan($filters) as $loanId => $fees) {
            $rows[$loanId] = [...($rows[$loanId] ?? ['payments' => 0, 'interest' => 0, 'penalty' => 0]), ...$fees];
        }

        $totalOf = fn (array $row): int => $row['interest'] + $row['penalty'] + $row['processing'] + $row['service'] + $row['other'];

        uksort($rows, fn (int $a, int $b): int => [$totalOf($rows[$b]), $a] <=> [$totalOf($rows[$a]), $b]);

        $perPage = (int) ($filters['per_page'] ?? 15);
        $currentPage = Paginator::resolveCurrentPage();
        $onPage = array_slice($rows, ($currentPage - 1) * $perPage, $perPage, true);

        $loans = Loan::query()
            ->whereIn('id', array_keys($onPage))
            ->select(['id', 'loan_account_number', 'borrower_id'])
            ->with('borrower:id,first_name,middle_name,last_name,suffix')
            ->get()
            ->keyBy('id');

        $items = collect($onPage)->map(fn (array $row, int $loanId): Loan => $loans[$loanId]->forceFill([
            'payments' => $row['payments'],
            'interest_income' => $row['interest'] / 100,
            'penalty_income' => $row['penalty'] / 100,
            'processing_fee' => $row['processing'] / 100,
            'service_fee' => $row['service'] / 100,
            'other_fees' => $row['other'] / 100,
            'total_income' => $totalOf($row) / 100,
        ]))->values();

        return [
            'page' => new PagePaginator($items, count($rows), $perPage, $currentPage, [
                'path' => Paginator::resolveCurrentPath(),
            ]),
            'totals' => $this->incomeByLoanTotals($filters, count($rows)),
        ];
    }

    /**
     * Totals over the WHOLE filtered set: the sums and the rounding
     * incomeReport() uses, so they equal its cards, and `payments` is the List
     * of Repayments `count`, for the same filters.
     *
     * @return array{count: int, payments: int, interest_income: float, penalty_income: float, processing_fee: float, service_fee: float, other_fees: float, total_income: float}
     */
    private function incomeByLoanTotals(array $filters, int $loanCount): array
    {
        $agg = $this->incomeRepaymentsQuery($filters)->toBase()->selectRaw('
            COUNT(*) as payment_count,
            COALESCE(SUM(repayments.interest_applied), 0) as interest_income,
            COALESCE(SUM(repayments.penalty_applied), 0) as penalty_income
        ')->first();

        $interest = round((float) ($agg->interest_income ?? 0), 2);
        $penalty = round((float) ($agg->penalty_income ?? 0), 2);
        $fees = $this->feeIncomeTotals($filters);

        return [
            'count' => $loanCount,
            'payments' => (int) ($agg->payment_count ?? 0),
            'interest_income' => $interest,
            'penalty_income' => $penalty,
            'processing_fee' => $fees['processing'],
            'service_fee' => $fees['service'],
            'other_fees' => $fees['other'],
            'total_income' => round($interest + $fees['processing'] + $fees['service'] + $fees['other'] + $penalty, 2),
        ];
    }

    // ── Aging ────────────────────────────────────────────────────────────

    public function agingReport(array $filters): array
    {
        $asOf = $this->resolveAsOfDate($filters);

        /**
         * Inclusive day-count boundaries, expressed as days past due.
         *
         * These must be DISJOINT and must exclude anything not yet late. The
         * old query anchored on `subDays($minDays - 1)`, which put a schedule
         * due today (0 days overdue) in "1–30" and counted anything due exactly
         * 30 / 60 / 90 days ago in two buckets at once, so the buckets never
         * summed to total overdue.
         *
         * @var array<string, array{0: int, 1: int|null}>
         */
        $buckets = [
            '1_30' => [1, 30],
            '31_60' => [31, 60],
            '61_90' => [61, 90],
            'over_90' => [91, null],
        ];

        $result = [];
        foreach ($buckets as $key => [$minDays, $maxDays]) {
            $query = $this->overdueScheduleQuery($filters, $asOf)
                ->where('due_date', '<=', $asOf->copy()->subDays($minDays)->toDateString());

            if ($maxDays !== null) {
                $query->where('due_date', '>=', $asOf->copy()->subDays($maxDays)->toDateString());
            }

            $result[$key] = [
                // Penalty included, so an overdue peso is counted the same way
                // here as in the Loan Balance Summary's `overdue` block.
                'amount' => round((float) (clone $query)->sum(DB::raw(AmortizationSchedule::remainingTotalSql())), 2),
                // Distinct LOANS touching this bucket. Amounts sum to `total`;
                // counts deliberately do not — one loan with a 20-day-late and
                // a 70-day-late instalment is a delinquent loan in both
                // buckets, and must not be double-counted in the total.
                'count' => (clone $query)->distinct()->count('loan_id'),
            ];
        }

        // Computed independently rather than by adding the buckets up, so that
        // "the buckets sum to the total" is a genuine assertion about the
        // boundaries and not a tautology.
        $overall = $this->overdueScheduleQuery($filters, $asOf)
            ->where('due_date', '<=', $asOf->copy()->subDay()->toDateString());

        $total = round((float) (clone $overall)->sum(DB::raw(AmortizationSchedule::remainingTotalSql())), 2);

        // Each bucket's part of the total, so the screen never divides one
        // figure by another.
        foreach ($result as $key => $bucket) {
            $result[$key]['share_percent'] = self::sharePercent($bucket['amount'], $total);
        }

        return [
            'as_of_date' => $asOf->toDateString(),
            'buckets' => $result,
            'total' => [
                'amount' => $total,
                'count' => (clone $overall)->distinct()->count('loan_id'),
                'share_percent' => $total > 0 ? 100 : null,
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Unpaid schedules on loans that can still owe, as of a given date.
     */
    private function overdueScheduleQuery(array $filters, Carbon $asOf): Builder
    {
        return AmortizationSchedule::query()
            ->whereIn('status', AmortizationSchedule::UNPAID_STATUSES)
            ->whereHas('loan', fn ($q) => $q->whereIn('status', Loan::COLLECTIBLE_STATUSES))
            ->tap(self::loanInBranches(self::branchScope($filters)))
            // Nothing that is not yet late may enter an aging bucket, whatever
            // the bucket boundaries do.
            //
            // Measured from the bare due date, and deliberately NOT through
            // AmortizationSchedule::pastGraceSql(). Aging buckets are a
            // prudential portfolio-quality measure and are conventionally
            // struck from the due date, exactly like the 90-day threshold in
            // CheckDefaultedLoans; honouring grace here would shift every
            // bucket boundary by the product's grace period and move reported
            // portfolio quality. That is a provisioning decision, not an
            // engineering one, so it is recorded rather than made. The
            // Due/Past Due list's `overdue_count` DOES honour grace, because it
            // is a collections figure rather than a prudential one — if these
            // two are ever unified, that is the difference to resolve first.
            //
            // Plain comparison, not whereDate(): `due_date` is a DATE column,
            // so DATE() strips nothing and only stops the column serving as an
            // index range bound. This is the root of every aging bucket and of
            // the PAR numerator, which are the heaviest scans in this file and
            // exactly the (loan_id, status, due_date) shape the composite index
            // on amortization_schedules exists to serve.
            ->where('due_date', '<', $asOf->toDateString());
    }

    /**
     * The Member Report's cards: the counts of memberCounts(), the same
     * definition its list uses, and the average principal of the loans released
     * in the date range.
     */
    public function borrowerReport(array $filters): array
    {
        $counts = $this->memberCounts($filters);

        $avgLoanSize = (float) Loan::whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches(self::branchScope($filters), 'branch_id'))
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('released_at', '<', self::nextDayStart($d)))
            ->avg('principal_amount') ?? 0;

        return [
            'total_active_borrowers' => $counts['active'],
            'new_borrowers' => $counts['new'],
            'avg_loan_size' => round($avgLoanSize, 2),
            'repeat_borrowers' => $counts['repeat'],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * One page of the members behind the Member Report's cards: everyone who
     * is active, new or repeat (memberCounts()), by name as displayed then id,
     * a total order across pages. `outstanding` is everything still owed
     * today (`total_outstanding`) on the loans `active_loans` counts.
     *
     * Costs the same queries for any page size: the page, its count, its
     * branches, the page's active loans, and their figures.
     */
    public function memberList(array $filters): LengthAwarePaginator
    {
        [$newSql, $newBindings] = self::memberCreatedInPeriodSql($filters);

        $page = $this->membersWithLoanFigures($filters)
            ->select([
                'borrowers.id',
                'borrowers.borrower_code',
                'borrowers.first_name',
                'borrowers.middle_name',
                'borrowers.last_name',
                'borrowers.suffix',
                'borrowers.branch_id',
                'member_loans.active_loans',
                'member_loans.loans_released',
                'member_loans.last_released_at',
            ])
            ->selectRaw("({$newSql}) as is_new_member", $newBindings)
            ->where(fn ($q) => $q
                ->where('member_loans.active_loans', '>', 0)
                ->orWhere('member_loans.loans_released', '>=', self::REPEAT_MEMBER_LOANS)
                ->orWhereRaw($newSql, $newBindings))
            ->with('branch:id,name')
            ->orderByRaw(self::BORROWER_NAME_SQL)
            ->orderBy('borrowers.id')
            ->paginate($filters['per_page'] ?? 15);

        $outstanding = $this->outstandingCentavosByMember($page->getCollection()->modelKeys(), $filters);

        return $page->through(fn (Borrower $member): array => [
            'borrower_id' => $member->id,
            'borrower_code' => $member->borrower_code,
            'borrower_name' => $member->full_name,
            'branch_name' => $member->branch?->name,
            'is_active' => (int) $member->active_loans > 0,
            'is_new' => (bool) $member->is_new_member,
            'is_repeat' => (int) $member->loans_released >= self::REPEAT_MEMBER_LOANS,
            'active_loans' => (int) $member->active_loans,
            'loans_released' => (int) $member->loans_released,
            'outstanding' => ($outstanding[$member->id] ?? 0) / 100,
            'last_release_date' => $member->last_released_at === null
                ? null
                : Carbon::parse($member->last_released_at)->toDateString(),
        ]);
    }

    /**
     * The one definition behind the cards and the list. Over members (never
     * pending or rejected registrations):
     *  - active: at least one collectible loan as of `date_to`;
     *  - new: the member was created in the period;
     *  - repeat: at least 2 ever-released loans.
     *
     * Active and repeat read the loans of the caller's branches, new the
     * member's own branch.
     *
     * @return array{active: int, new: int, repeat: int}
     */
    public function memberCounts(array $filters): array
    {
        [$newSql, $newBindings] = self::memberCreatedInPeriodSql($filters);

        $counts = $this->membersWithLoanFigures($filters)
            ->toBase()
            ->selectRaw('COALESCE(SUM(member_loans.active_loans > 0), 0) as active_members')
            ->selectRaw("COALESCE(SUM({$newSql}), 0) as new_members", $newBindings)
            ->selectRaw('COALESCE(SUM(member_loans.loans_released >= ?), 0) as repeat_members', [self::REPEAT_MEMBER_LOANS])
            ->first();

        return [
            'active' => (int) $counts->active_members,
            'new' => (int) $counts->new_members,
            'repeat' => (int) $counts->repeat_members,
        ];
    }

    /**
     * Members, each joined to their loans' figures in one derived table:
     * `loans_released`, `active_loans` and `last_released_at`. Null for a member
     * with no ever-released loan in scope.
     */
    private function membersWithLoanFigures(array $filters): Builder
    {
        [$activeSql, $activeBindings] = self::collectibleAsOfSql($filters);

        $perMember = DB::table('loans')
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches(self::branchScope($filters), 'loans.branch_id'))
            ->select('loans.borrower_id')
            ->selectRaw('COUNT(*) as loans_released')
            ->selectRaw("SUM({$activeSql}) as active_loans", $activeBindings)
            ->selectRaw('MAX(loans.released_at) as last_released_at')
            ->groupBy('loans.borrower_id');

        return Borrower::query()
            ->members()
            ->leftJoinSub($perMember, 'member_loans', 'member_loans.borrower_id', '=', 'borrowers.id');
    }

    /**
     * Everything still owed today on each member's active loans, in whole
     * centavos by member id.
     *
     * @param  list<int>  $memberIds
     * @return array<int, int>
     */
    private function outstandingCentavosByMember(array $memberIds, array $filters): array
    {
        if ($memberIds === []) {
            return [];
        }

        [$activeSql, $activeBindings] = self::collectibleAsOfSql($filters);

        $owners = DB::table('loans')
            ->whereIn('loans.borrower_id', $memberIds)
            ->tap(self::inBranches(self::branchScope($filters), 'loans.branch_id'))
            ->whereRaw($activeSql, $activeBindings)
            ->pluck('loans.borrower_id', 'loans.id');

        $outstanding = [];

        foreach (app(LoanListTotals::class)->byLoan($owners->keys()->all()) as $loanId => $figures) {
            $memberId = (int) $owners[$loanId];
            $outstanding[$memberId] = ($outstanding[$memberId] ?? 0) + (int) round($figures['total_outstanding'] * 100);
        }

        return $outstanding;
    }

    /**
     * A collectible loan as of `date_to`: in a collectible status and not
     * released after that day. `loans.status` is today's, so a loan that was
     * collectible on `date_to` and has since finished does not count.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private static function collectibleAsOfSql(array $filters): array
    {
        $statuses = Loan::COLLECTIBLE_STATUSES;
        $inStatus = 'loans.status IN ('.implode(', ', array_fill(0, count($statuses), '?')).')';

        if (empty($filters['date_to'])) {
            return [$inStatus, $statuses];
        }

        return [
            "({$inStatus} AND (loans.released_at IS NULL OR loans.released_at < ?))",
            [...$statuses, self::nextDayStart($filters['date_to'])],
        ];
    }

    /**
     * A member created in the period, in the caller's branches.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private static function memberCreatedInPeriodSql(array $filters): array
    {
        $branchIds = self::branchScope($filters);

        if ($branchIds === []) {
            return ['0 = 1', []];
        }

        $conditions = [];
        $bindings = [];

        if ($branchIds !== null) {
            $conditions[] = 'borrowers.branch_id IN ('.implode(', ', array_fill(0, count($branchIds), '?')).')';
            $bindings = $branchIds;
        }

        if (! empty($filters['date_from'])) {
            $conditions[] = 'borrowers.created_at >= ?';
            $bindings[] = self::dayStart($filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $conditions[] = 'borrowers.created_at < ?';
            $bindings[] = self::nextDayStart($filters['date_to']);
        }

        return [$conditions === [] ? '1 = 1' : '('.implode(' AND ', $conditions).')', $bindings];
    }

    // ── Borrowers with Loans Released ────────────────────────────────────

    /**
     * One page of borrowers, each with the loans released to them in the
     * period.
     *
     * The loans releasesQuery() selects are grouped in a derived table and
     * joined to `borrowers`, so the outer query is ungrouped and the paginator
     * counts BORROWERS, not loans. Ordered by the borrower's name as
     * displayed, then borrower id, a total order across pages. Each Borrower
     * carries `loan_count`, `total_principal` and `last_released_at` as the
     * database computed them, and `releasedLoans`: those same loans, oldest
     * release first, loaded for the whole page in one query.
     */
    public function borrowersReleased(array $filters): LengthAwarePaginator
    {
        $perBorrower = $this->releasedLoansQuery($filters)
            ->select('loans.borrower_id')
            ->selectRaw('COUNT(*) as loan_count')
            ->selectRaw('COALESCE(SUM(loans.principal_amount), 0) as total_principal')
            ->selectRaw('MAX(loans.released_at) as last_released_at')
            ->groupBy('loans.borrower_id');

        $page = Borrower::query()
            ->joinSub($perBorrower, 'per_borrower', 'per_borrower.borrower_id', '=', 'borrowers.id')
            ->select([
                'borrowers.id',
                'borrowers.first_name',
                'borrowers.middle_name',
                'borrowers.last_name',
                'borrowers.suffix',
                'per_borrower.loan_count',
                'per_borrower.total_principal',
                'per_borrower.last_released_at',
            ])
            ->orderByRaw(self::BORROWER_NAME_SQL)
            ->orderBy('borrowers.id')
            ->paginate($filters['per_page'] ?? 15);

        $borrowerIds = $page->getCollection()->modelKeys();

        $loans = $borrowerIds === []
            ? collect()
            : $this->releasedLoansQuery($filters)
                ->whereIn('loans.borrower_id', $borrowerIds)
                ->select(['loans.id', 'loans.borrower_id', 'loans.loan_account_number', 'loans.released_at', 'loans.status'])
                ->orderBy('loans.released_at')
                ->orderBy('loans.id')
                ->get()
                ->groupBy('borrower_id');

        $page->getCollection()->each(
            fn (Borrower $borrower) => $borrower->setRelation('releasedLoans', $loans->get($borrower->id, collect())->values()),
        );

        return $page;
    }

    /**
     * Totals over the WHOLE filtered set. `loan_count` and `total_principal`
     * are the List of Releases `count` and `total_principal` for the same
     * filters.
     *
     * @return array{count: int, loan_count: int, total_principal: float}
     */
    public function borrowersReleasedTotals(array $filters): array
    {
        $agg = $this->releasedLoansQuery($filters)->toBase()->selectRaw('
            COUNT(DISTINCT loans.borrower_id) as borrower_count,
            COUNT(*) as loan_count,
            COALESCE(SUM(loans.principal_amount), 0) as total_principal
        ')->first();

        return [
            'count' => (int) ($agg->borrower_count ?? 0),
            'loan_count' => (int) ($agg->loan_count ?? 0),
            'total_principal' => round((float) ($agg->total_principal ?? 0), 2),
        ];
    }

    /**
     * The loans the List of Releases selects for the same filters, unordered
     * so it can be grouped or re-ordered.
     */
    private function releasedLoansQuery(array $filters): Builder
    {
        return $this->releasesQuery($filters)->reorder();
    }

    public function disbursementReport(array $filters): array
    {
        $scope = LoanScope::fromFilters($filters);

        $query = Loan::whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('released_at', '<', self::nextDayStart($d)))
            ->tap(self::inBranches(self::branchScope($filters), 'branch_id'))
            ->tap($scope->loans());

        $loansReleased = (clone $query)->count();
        $totalDisbursed = (float) (clone $query)->sum('net_proceeds');
        $avgDisbursement = $loansReleased > 0 ? round($totalDisbursed / $loansReleased, 2) : 0;

        $pendingRelease = Loan::where('status', 'approved')
            ->tap(self::inBranches(self::branchScope($filters), 'branch_id'))
            ->tap($scope->loans())
            ->count();

        return [
            'loans_released' => $loansReleased,
            'total_disbursed' => round($totalDisbursed, 2),
            'avg_disbursement' => $avgDisbursement,
            'pending_release' => $pendingRelease,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    // ── Cash Flow / Cash Position ────────────────────────────────────────

    /**
     * Money in vs money out for a period.
     *
     * Cash IN is what actually crossed the counter: posted repayments — scoped
     * through releasedLoanScope() so the figure reconciles exactly with
     * dailyCollection()'s `total_received` for the same period — plus share
     * capital paid in on its own.
     *
     * Share capital withheld from a loan at release (a ledger row carrying a
     * `loan_id`, written by ShareCapitalReleaseCredit) is NOT cash in: the
     * money was kept out of the loan, never received. Those rows are left out
     * of `inflows`, `outflows` and the `share_capital` cash figures, and
     * reported under `non_cash.share_capital_at_release` instead.
     *
     * A payment's share capital build-up (a ledger row carrying a
     * `repayment_id`, written by RepaymentService on a loan with `scb_amount`)
     * IS cash, but it is already counted: it is the payment's `overpayment`,
     * inside `inflows.repayments`. Counting the ledger row again under
     * `share_capital_credit` reported the build-up twice, and a void's
     * reversal debit (which carries the same `repayment_id`) as cash paid out
     * that never left the till. Those rows are left out of every cash figure
     * too, and reported under `share_capital.build_up_from_payments` (net),
     * with `build_up_credit` and `build_up_debit` beside it.
     *
     * The Share Capital report counts all three kinds, because each moved the
     * members' equity. For the same period and branch:
     *
     *     report credits = share_capital.credit + share_capital.build_up_credit
     *                      + non_cash.share_capital_at_release
     *     report debits  = share_capital.debit + share_capital.build_up_debit
     *
     * Cash OUT is `net_proceeds`, NOT `principal_amount`. Deductions are
     * withheld at release and never leave the till, so booking the gross
     * principal would overstate the outflow by exactly `total_deductions`;
     * that figure is reported separately under `non_cash` and is excluded from
     * every total.
     *
     * `branch_id` is honoured through the branch each share capital row
     * posted in (BranchAttribution: the row's own `branch_id`, or, on a row
     * not yet attributed, its member's branch) — the exact scoping
     * shareCapital() applies, under the same `posted_branch` name, so a
     * branch-filtered Cash Flow and the Share Capital report select the same
     * ledger rows for the same period and branch. `share_capital.branch_scope`
     * reports which of the two applied: `posted_branch` when `branch_id` is
     * set, `organisation` when it is not.
     *
     * Share capital is still deliberately absent from `by_branch`: unfiltered,
     * it cannot be attributed to a branch row at all without double-counting
     * members whose branch is unset. `by_branch` therefore reconciles to the
     * loan cash only; add the `share_capital` block back to reach the headline
     * `inflows.total` / `outflows.total`.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function cashFlow(array $filters): array
    {
        [$from, $to] = $this->resolveDateRange($filters);
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $branchIds = self::branchScope($filters);
        // Product and officer narrow the loan cash (repayments and releases),
        // and the collector the repayments; share capital has no such field and
        // stays whole (MetricCatalog::REPORTS says which figures follow which).
        $scope = LoanScope::fromFilters($filters);

        $inflow = Repayment::query()
            ->where('status', 'posted')
            ->whereBetween('payment_date', [$fromDate, $toDate])
            ->whereHas('loan', $this->releasedLoanScope($branchIds, $scope))
            ->tap($scope->receipts())
            ->selectRaw('
                COUNT(*) as entry_count,
                COALESCE(SUM(principal_applied), 0) as principal_applied,
                COALESCE(SUM(interest_applied), 0) as interest_applied,
                COALESCE(SUM(penalty_applied), 0) as penalty_applied,
                COALESCE(SUM(insurance_applied), 0) as insurance_applied,
                COALESCE(SUM(overpayment), 0) as overpayment
            ')
            ->first();

        // A registered existing loan's release paid out under the old books
        // (Existing Loans plan §6.1): no cash left Lendy's till.
        $release = Loan::query()
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->where('registration_source', '!=', Loan::REGISTRATION_SOURCE_EXISTING_LOAN)
            ->where('released_at', '>=', self::dayStart($fromDate))
            ->where('released_at', '<', self::nextDayStart($toDate))
            ->tap(self::inBranches($branchIds, 'branch_id'))
            ->tap($scope->loans())
            ->selectRaw('
                COUNT(*) as loan_count,
                COALESCE(SUM(principal_amount), 0) as principal_amount,
                COALESCE(SUM(total_deductions), 0) as total_deductions,
                COALESCE(SUM(net_proceeds), 0) as net_proceeds
            ')
            ->first();

        // Scoped through the branch each row posted in, identically to
        // shareCapital().
        // A row with a `loan_id` was withheld at release, not paid in; a row
        // with a `repayment_id` is a payment's build-up (or its void's
        // reversal), cash already inside the repayment line. Both are summed
        // apart and kept out of every cash figure; only the rows with neither
        // are share capital paid in or out on its own. A row with a
        // `savings_transaction_id` moved from the member's savings (gap round
        // S3): no cash moved, so it is summed apart too. So is a row the share
        // capital import brought over (`is_imported`): its money moved before
        // Lendy, under the old books (finish run round 2, decision 13).
        $share = DB::table('share_capital_ledger')
            ->tap(BranchAttribution::shareCapitalInBranches($branchIds))
            ->whereBetween('date', [$fromDate, $toDate])
            ->selectRaw('
                COALESCE(SUM(CASE WHEN loan_id IS NULL AND repayment_id IS NULL AND savings_transaction_id IS NULL AND is_imported = 0 THEN 1 ELSE 0 END), 0) as entry_count,
                COALESCE(SUM(CASE WHEN loan_id IS NULL AND repayment_id IS NULL AND savings_transaction_id IS NULL AND is_imported = 0 THEN credit ELSE 0 END), 0) as credit,
                COALESCE(SUM(CASE WHEN loan_id IS NULL AND repayment_id IS NULL AND savings_transaction_id IS NULL AND is_imported = 0 THEN debit ELSE 0 END), 0) as debit,
                COALESCE(SUM(CASE WHEN loan_id IS NOT NULL THEN credit - debit ELSE 0 END), 0) as at_release,
                COALESCE(SUM(CASE WHEN savings_transaction_id IS NOT NULL THEN credit - debit ELSE 0 END), 0) as from_savings,
                COALESCE(SUM(CASE WHEN is_imported = 1 THEN credit ELSE 0 END), 0) as imported_credit,
                COALESCE(SUM(CASE WHEN is_imported = 1 THEN debit ELSE 0 END), 0) as imported_debit,
                COALESCE(SUM(CASE WHEN loan_id IS NULL AND repayment_id IS NOT NULL THEN credit ELSE 0 END), 0) as build_up_credit,
                COALESCE(SUM(CASE WHEN loan_id IS NULL AND repayment_id IS NOT NULL THEN debit ELSE 0 END), 0) as build_up_debit
            ')
            ->first();

        $principalIn = round((float) ($inflow->principal_applied ?? 0), 2);
        $interestIn = round((float) ($inflow->interest_applied ?? 0), 2);
        $penaltyIn = round((float) ($inflow->penalty_applied ?? 0), 2);
        $overpaymentIn = round((float) ($inflow->overpayment ?? 0), 2);
        // The insurance premium payments collected first: cash in, held for
        // the insurer, never income.
        $insuranceIn = round((float) ($inflow->insurance_applied ?? 0), 2);
        // Sum the ALREADY-ROUNDED components so "the parts add up to the whole"
        // holds exactly at two decimals instead of to within a rounding error.
        $repaymentsIn = round($principalIn + $interestIn + $penaltyIn + $insuranceIn + $overpaymentIn, 2);

        $shareScope = $branchIds !== null ? 'posted_branch' : 'organisation';
        $shareCredit = round((float) ($share->credit ?? 0), 2);
        $shareDebit = round((float) ($share->debit ?? 0), 2);
        $shareAtRelease = round((float) ($share->at_release ?? 0), 2);
        $shareFromSavings = round((float) ($share->from_savings ?? 0), 2);
        $shareImportedCredit = round((float) ($share->imported_credit ?? 0), 2);
        $shareImportedDebit = round((float) ($share->imported_debit ?? 0), 2);
        $buildUpCredit = round((float) ($share->build_up_credit ?? 0), 2);
        $buildUpDebit = round((float) ($share->build_up_debit ?? 0), 2);
        $netProceedsOut = round((float) ($release->net_proceeds ?? 0), 2);

        $totalIn = round($repaymentsIn + $shareCredit, 2);
        $totalOut = round($netProceedsOut + $shareDebit, 2);
        $byBranch = $this->cashFlowByBranch($fromDate, $toDate, $branchIds, $scope);

        return [
            'date_from' => $fromDate,
            'date_to' => $toDate,
            'inflows' => [
                'repayments' => [
                    'principal' => $principalIn,
                    'interest' => $interestIn,
                    'penalty' => $penaltyIn,
                    'insurance' => $insuranceIn,
                    'overpayment' => $overpaymentIn,
                    'total' => $repaymentsIn,
                    'count' => (int) ($inflow->entry_count ?? 0),
                ],
                'share_capital_credit' => $shareCredit,
                'total' => $totalIn,
            ],
            'outflows' => [
                'releases' => [
                    'net_proceeds' => $netProceedsOut,
                    'total' => $netProceedsOut,
                    'count' => (int) ($release->loan_count ?? 0),
                ],
                'share_capital_debit' => $shareDebit,
                'total' => $totalOut,
            ],
            'net_movement' => round($totalIn - $totalOut, 2),
            // Booked against the loan but never disbursed, so it is NOT cash
            // out and is excluded from `outflows`.
            'non_cash' => [
                'principal_released' => round((float) ($release->principal_amount ?? 0), 2),
                'total_deductions' => round((float) ($release->total_deductions ?? 0), 2),
                // Part of the deductions withheld at release, credited to the
                // members' share capital ledgers: their equity, never cash in.
                'share_capital_at_release' => $shareAtRelease,
                // Moved from the members' savings to their share capital: one
                // liability to equity, never cash in.
                'share_capital_from_savings' => $shareFromSavings,
                // Brought over from the cooperative's earlier books by the
                // share capital import: the money moved before Lendy.
                'share_capital_imported_credit' => $shareImportedCredit,
                'share_capital_imported_debit' => $shareImportedDebit,
                'note' => 'Deductions are withheld at release and never leave the till; principal_released = net_proceeds + total_deductions. share_capital_at_release is the share capital withheld from loans at release and credited to the members\' share capital: it is in their Share Capital balance but was never received as cash, so it is excluded from inflows and from share_capital. share_capital_from_savings is share capital moved from the members\' savings accounts: no cash moved, so it is excluded the same way. share_capital_imported_credit and share_capital_imported_debit are the share capital entries brought over from the cooperative\'s earlier books by Data Import: their money moved before Lendy, so they are excluded the same way.',
            ],
            // Same scope vocabulary as the Share Capital report. `credit`,
            // `debit`, `net_movement` and `count` are share capital paid in and
            // out on its own; with the build-up and
            // non_cash.share_capital_at_release added back, they equal that
            // report's credits and debits for the same period and branch.
            'share_capital' => [
                'branch_scope' => $shareScope,
                'credit' => $shareCredit,
                'debit' => $shareDebit,
                'net_movement' => round($shareCredit - $shareDebit, 2),
                'count' => (int) ($share->entry_count ?? 0),
                // Credited from payments on loans with share capital build-up,
                // net of any void's reversal. Already cash inside
                // inflows.repayments (its overpayment), so in no total here.
                'build_up_from_payments' => round($buildUpCredit - $buildUpDebit, 2),
                'build_up_credit' => $buildUpCredit,
                'build_up_debit' => $buildUpDebit,
                'note' => ($branchIds !== null
                    ? 'branch_id is honoured through the branch each share capital entry posted in; an entry recorded before entries carried a branch, and not yet attributed, counts in the member\'s branch. This matches the Share Capital report.'
                    : 'No branch filter applied, so these figures are organisation-wide.')
                    .' In by_branch, share capital paid in and out on its own is in the row of the branch each entry posted in (inflow_share_capital, outflow_share_capital, inside inflow_total and outflow_total), so the rows add up to the statement totals; an entry with no branch whose member has none is in an Unassigned row.'
                    .' credit and debit are share capital paid in and out on its own. build_up_from_payments is the share capital build-up credited from loan payments, net of void reversals: that cash is already in inflows.repayments (as overpayment), so it is in no total here. Share capital withheld at release is under non_cash.share_capital_at_release. The Share Capital report\'s credits for the same period and branch = credit + build_up_credit + non_cash.share_capital_at_release + non_cash.share_capital_from_savings + non_cash.share_capital_imported_credit; its debits = debit + build_up_debit + non_cash.share_capital_imported_debit.',
            ],
            'by_branch' => $byBranch,
            // The rows' loan cash plus the share capital paid in and out on
            // its own, by the branch it posted in: the statement's inflows.total,
            // outflows.total and net_movement.
            'by_branch_totals' => self::columnTotals($byBranch, [
                'inflow_repayments' => 'money',
                'inflow_share_capital' => 'money',
                'inflow_total' => 'money',
                'outflow_net_proceeds' => 'money',
                'outflow_share_capital' => 'money',
                'outflow_total' => 'money',
                'net_movement' => 'money',
                'principal_released' => 'money',
            ]),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Per-branch cash, merged from one inflow, one outflow and one share
     * capital aggregate.
     *
     * `loans.branch_id` is NOT NULL, so every peso of loan cash lands in
     * exactly one branch. Share capital paid in and out on its own (no
     * `loan_id`, no `repayment_id`, the statement's share_capital_credit and
     * share_capital_debit) is placed by the branch it posted in
     * (BranchAttribution, Phase 6 decision 16; a row not yet attributed by its
     * member's branch, decision 5c), and a row with neither lands in an
     * "Unassigned" row (`branch_id` null), so the rows add up to the
     * statement's totals. Every
     * active branch has a row, ₱0.00 when it had no cash movement.
     *
     * @return array<int, array<string, mixed>>
     */
    private function cashFlowByBranch(string $fromDate, string $toDate, ?array $branchIds, LoanScope $scope): array
    {
        $inflows = DB::table('repayments')
            ->join('loans', 'loans.id', '=', 'repayments.loan_id')
            ->where('repayments.status', 'posted')
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches($branchIds, 'loans.branch_id'))
            ->tap($scope->loans())
            ->tap($scope->receipts())
            ->whereBetween('repayments.payment_date', [$fromDate, $toDate])
            ->groupBy('loans.branch_id')
            ->selectRaw('
                loans.branch_id,
                COUNT(*) as entry_count,
                COALESCE(SUM(repayments.principal_applied), 0) as principal_applied,
                COALESCE(SUM(repayments.interest_applied), 0) as interest_applied,
                COALESCE(SUM(repayments.penalty_applied), 0) as penalty_applied,
                COALESCE(SUM(repayments.insurance_applied), 0) as insurance_applied,
                COALESCE(SUM(repayments.overpayment), 0) as overpayment
            ')
            ->get()
            ->keyBy(fn ($row) => (int) $row->branch_id);

        $outflows = DB::table('loans')
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->where('loans.registration_source', '!=', Loan::REGISTRATION_SOURCE_EXISTING_LOAN)
            ->tap(self::inBranches($branchIds, 'loans.branch_id'))
            ->tap($scope->loans())
            ->where('loans.released_at', '>=', self::dayStart($fromDate))
            ->where('loans.released_at', '<', self::nextDayStart($toDate))
            ->groupBy('loans.branch_id')
            ->selectRaw('
                loans.branch_id,
                COUNT(*) as loan_count,
                COALESCE(SUM(loans.total_deductions), 0) as total_deductions,
                COALESCE(SUM(loans.net_proceeds), 0) as net_proceeds,
                COALESCE(SUM(loans.principal_amount), 0) as principal_released
            ')
            ->get()
            ->keyBy(fn ($row) => (int) $row->branch_id);

        // The same rows as cashFlow()'s share capital credit and debit,
        // grouped by the branch each posted in: imported rows are no cash.
        $postedBranch = BranchAttribution::shareCapitalBranchSql();
        $share = DB::table('share_capital_ledger')
            ->leftJoin('borrowers', 'borrowers.id', '=', 'share_capital_ledger.borrower_id')
            ->whereNull('share_capital_ledger.loan_id')
            ->whereNull('share_capital_ledger.repayment_id')
            ->whereNull('share_capital_ledger.savings_transaction_id')
            ->where('share_capital_ledger.is_imported', false)
            ->tap(BranchAttribution::shareCapitalInBranches($branchIds))
            ->whereBetween('share_capital_ledger.date', [$fromDate, $toDate])
            ->groupByRaw($postedBranch)
            ->selectRaw('
                '.$postedBranch.' as branch_id,
                COUNT(*) as entry_count,
                COALESCE(SUM(share_capital_ledger.credit), 0) as credit,
                COALESCE(SUM(share_capital_ledger.debit), 0) as debit
            ')
            ->get()
            ->keyBy(fn ($row) => $row->branch_id === null ? 0 : (int) $row->branch_id);

        $withActivity = $inflows->keys()
            ->merge($outflows->keys())
            ->merge($share->keys())
            ->reject(fn (int $id) => $id === 0)
            ->unique()
            ->values()
            ->all();

        $branches = $this->breakdownBranches($branchIds, $withActivity);
        if ($share->has(0)) {
            $branches->push((object) ['id' => null, 'name' => 'Unassigned']);
        }

        return $branches->map(function (object $branch) use ($inflows, $outflows, $share) {
            $in = $branch->id === null ? null : $inflows->get($branch->id);
            $out = $branch->id === null ? null : $outflows->get($branch->id);
            $members = $share->get($branch->id ?? 0);

            $principal = round((float) ($in->principal_applied ?? 0), 2);
            $interest = round((float) ($in->interest_applied ?? 0), 2);
            $penalty = round((float) ($in->penalty_applied ?? 0), 2);
            $insurance = round((float) ($in->insurance_applied ?? 0), 2);
            $overpayment = round((float) ($in->overpayment ?? 0), 2);
            $repayments = round($principal + $interest + $penalty + $insurance + $overpayment, 2);
            $netProceeds = round((float) ($out->net_proceeds ?? 0), 2);
            $shareCredit = round((float) ($members->credit ?? 0), 2);
            $shareDebit = round((float) ($members->debit ?? 0), 2);
            $inflowTotal = round($repayments + $shareCredit, 2);
            $outflowTotal = round($netProceeds + $shareDebit, 2);

            return [
                'branch_id' => $branch->id,
                'branch_name' => $branch->name,
                'inflow_principal' => $principal,
                'inflow_interest' => $interest,
                'inflow_penalty' => $penalty,
                'inflow_insurance' => $insurance,
                'inflow_overpayment' => $overpayment,
                'inflow_repayments' => $repayments,
                'inflow_share_capital' => $shareCredit,
                'inflow_total' => $inflowTotal,
                'repayment_count' => (int) ($in->entry_count ?? 0),
                'outflow_net_proceeds' => $netProceeds,
                'outflow_share_capital' => $shareDebit,
                'outflow_total' => $outflowTotal,
                'release_count' => (int) ($out->loan_count ?? 0),
                'share_capital_count' => (int) ($members->entry_count ?? 0),
                'total_deductions' => round((float) ($out->total_deductions ?? 0), 2),
                // The principal of the loans released, the statement's
                // non_cash.principal_released for the branch: booked, not cash.
                'principal_released' => round((float) ($out->principal_released ?? 0), 2),
                'net_movement' => round($inflowTotal - $outflowTotal, 2),
            ];
        })->all();
    }

    // ── Collection Efficiency ────────────────────────────────────────────

    /**
     * Amount due vs amount collected, overall and segmented by branch and month.
     *
     * Counted by period, exactly as dailyCollection() counts: the overall
     * figures ARE periodCollection(), so the two reports can never disagree,
     * and each branch row and month bucket applies the same rule to its own
     * periods (a month bucket holds the periods that fell due in it). No rate
     * exceeds 100%: a payment that settles June's arrears in August counts
     * towards June's periods, not August's.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function collectionEfficiency(array $filters): array
    {
        [$from, $to] = $this->resolveDateRange($filters);
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $branchIds = self::branchScope($filters);
        $scope = LoanScope::fromFilters($filters);
        $byBranch = $this->collectionEfficiencyByBranch($fromDate, $toDate, $branchIds, $scope);

        return array_merge(
            $this->periodCollection($fromDate, $toDate, $branchIds, $scope),
            [
                'date_from' => $fromDate,
                'date_to' => $toDate,
                'by_branch' => $byBranch,
                // Every period is in exactly one branch row, so these equal
                // the headline figures. The rate is a ratio and has no total.
                'by_branch_totals' => self::columnTotals($byBranch, [
                    'total_due' => 'money',
                    'total_collected' => 'money',
                    'uncollected' => 'money',
                ]),
                'by_period' => $this->collectionEfficiencyByPeriod($from, $to, $branchIds, $scope),
                'note' => 'Counted by period: collected is the principal and interest paid on the periods due in the selected dates (each branch, each due month), capped at what each period owes, so no rate exceeds 100%. Penalty collected and total cash received are separate figures.',
                'generated_at' => now()->toDateTimeString(),
            ],
        );
    }

    /**
     * The four figures every collection-efficiency row carries.
     *
     * @return array{total_due: float, total_collected: float, collection_rate: float, uncollected: float}
     */
    private function collectionEfficiencyFigures(float $due, float $collected): array
    {
        $due = round($due, 2);
        $collected = round($collected, 2);

        return [
            'total_due' => $due,
            'total_collected' => $collected,
            // Whole percent, e.g. 12.5 means 12.5%.
            'collection_rate' => $due > 0 ? round($collected / $due * 100, 2) : 0.0,
            'uncollected' => round(max(0, $due - $collected), 2),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function collectionEfficiencyByBranch(string $fromDate, string $toDate, ?array $branchIds, LoanScope $scope): array
    {
        $rows = $this->periodsDueQuery($fromDate, $toDate, $branchIds, $scope)
            ->groupBy('loans.branch_id')
            ->selectRaw('loans.branch_id, '.self::periodFiguresSql())
            ->get()
            ->keyBy(fn ($row) => (int) $row->branch_id);

        // Every active branch, ₱0.00 when nothing fell due there (decision 5c).
        return $this->breakdownBranches($branchIds, $rows->keys()->all())
            ->map(fn (object $branch) => array_merge(
                [
                    'branch_id' => $branch->id,
                    'branch_name' => $branch->name,
                ],
                $this->collectionEfficiencyFigures(
                    (float) ($rows->get($branch->id)->total_due ?? 0),
                    (float) ($rows->get($branch->id)->total_collected ?? 0),
                ),
            ))->all();
    }

    /**
     * One row per calendar month touched by the range, gaps included as zeros
     * so a chart never silently skips a month with no activity.
     *
     * @return array<int, array<string, mixed>>
     */
    private function collectionEfficiencyByPeriod(Carbon $from, Carbon $to, ?array $branchIds, LoanScope $scope): array
    {
        $months = $this->periodsDueQuery($from->toDateString(), $to->toDateString(), $branchIds, $scope)
            ->groupByRaw("DATE_FORMAT(amortization_schedules.due_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(amortization_schedules.due_date, '%Y-%m') as period, ".self::periodFiguresSql())
            ->get()
            ->keyBy('period');

        return array_map(fn (array $bucket) => array_merge(
            $bucket,
            $this->collectionEfficiencyFigures(
                (float) ($months->get($bucket['period'])->total_due ?? 0),
                (float) ($months->get($bucket['period'])->total_collected ?? 0),
            ),
        ), $this->monthBuckets($from, $to));
    }

    // ── Loan Portfolio by Product ────────────────────────────────────────

    /**
     * Portfolio, risk and pricing per loan product.
     *
     * Scoped exactly like loanBalanceSummary() — same statuses, same
     * `released_at` date filters, same branch filter — so the summed
     * `total_released` here equals that report's `portfolio.total_released`
     * for identical filters. The schedule aggregate is pre-grouped per loan in
     * a derived table (see loanScheduleTotals()) so the join cannot multiply
     * `principal_amount` by the number of schedules.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function portfolioByProduct(array $filters): array
    {
        $today = Carbon::today();
        $parCutoff = $today->copy()->subDays(self::PAR_THRESHOLD_DAYS);
        $collectible = implode(', ', array_fill(0, count(Loan::COLLECTIBLE_STATUSES), '?'));

        $rows = DB::table('loans')
            ->join('loan_products', 'loan_products.id', '=', 'loans.loan_product_id')
            ->leftJoinSub(
                $this->loanScheduleTotals($today, $parCutoff),
                'schedule_totals',
                'schedule_totals.loan_id',
                '=',
                'loans.id',
            )
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches(self::branchScope($filters), 'loans.branch_id'))
            ->tap(LoanScope::fromFilters($filters)->loans())
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '>=', self::dayStart($d)))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->where('loans.released_at', '<', self::nextDayStart($d)))
            ->groupBy('loan_products.id', 'loan_products.name')
            ->selectRaw('
                loan_products.id as product_id,
                loan_products.name as product_name,
                COUNT(loans.id) as loan_count,
                COALESCE(SUM(loans.principal_amount), 0) as total_released,
                COALESCE(AVG(loans.interest_rate), 0) as avg_interest_rate,
                COALESCE(SUM(schedule_totals.remaining_principal), 0) as remaining_principal,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN schedule_totals.remaining_principal END), 0) as outstanding_principal,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN COALESCE(schedule_totals.remaining_total, 0) + GREATEST(loans.insurance_remaining_balance, 0) END), 0) as total_outstanding,
                COALESCE(SUM(loans.insurance_remaining_balance), 0) as insurance_remaining,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN schedule_totals.overdue_amount END), 0) as overdue_amount,
                COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') AND schedule_totals.is_at_risk = 1 THEN schedule_totals.remaining_principal ELSE 0 END), 0) as at_risk_amount
            ', [...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES])
            ->orderByRaw('total_released DESC')
            ->get();

        $grandReleased = (float) $rows->sum(fn ($r) => (float) $r->total_released);
        $grandRemainingPrincipal = (float) $rows->sum(fn ($r) => (float) $r->remaining_principal);
        $grandOutstandingPrincipal = (float) $rows->sum(fn ($r) => (float) $r->outstanding_principal);
        $grandInsurance = (float) $rows->sum(fn ($r) => (float) $r->insurance_remaining);
        $grandTotalOutstanding = (float) $rows->sum(fn ($r) => (float) $r->total_outstanding);
        $grandOverdue = (float) $rows->sum(fn ($r) => (float) $r->overdue_amount);
        $grandAtRisk = (float) $rows->sum(fn ($r) => (float) $r->at_risk_amount);
        $grandLoanCount = (int) $rows->sum(fn ($r) => (int) $r->loan_count);
        $weightedRate = (float) $rows->sum(fn ($r) => (float) $r->avg_interest_rate * (int) $r->loan_count);

        $products = $rows->map(function ($row) use ($grandReleased, $grandOutstandingPrincipal) {
            // The deprecated alias keeps every ever-released loan (round fz);
            // PAR is over the collectible loans' unpaid principal (one basis,
            // Arvin 2026-11-19).
            $remainingPrincipal = round((float) $row->remaining_principal, 2);
            $collectiblePrincipal = round((float) $row->outstanding_principal, 2);
            $released = round((float) $row->total_released, 2);
            $atRisk = round((float) $row->at_risk_amount, 2);

            return [
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'loan_count' => (int) $row->loan_count,
                'total_released' => $released,
                // Everything owed and the unpaid principal on the collectible
                // loans, as on the loan pages.
                'total_outstanding' => round((float) $row->total_outstanding, 2),
                'outstanding_principal' => round((float) $row->outstanding_principal, 2),
                // Deprecated alias: principal plus premium.
                'outstanding' => round($remainingPrincipal + (float) $row->insurance_remaining, 2),
                'avg_interest_rate' => round((float) $row->avg_interest_rate, self::RATE_SCALE),
                'overdue_amount' => round((float) $row->overdue_amount, 2),
                'at_risk_amount' => $atRisk,
                // Whole percent, e.g. 12.5 means 12.5%.
                'par_ratio' => $collectiblePrincipal > 0 ? round($atRisk / $collectiblePrincipal * 100, 2) : 0.0,
                'portfolio_share' => $grandReleased > 0 ? round($released / $grandReleased * 100, 2) : 0.0,
                // Its share of the unpaid principal of every product's
                // collectible loans, whole percent to two places; null when
                // nothing is owed.
                'outstanding_share' => self::sharePercent((float) $row->outstanding_principal, $grandOutstandingPrincipal),
            ];
        })->values()->all();

        return [
            'as_of_date' => $today->toDateString(),
            'par_threshold_days' => self::PAR_THRESHOLD_DAYS,
            'products' => $products,
            'outstanding_share_named' => self::OUTSTANDING_SHARE_NAMED,
            // The products the share names, largest first; the rest are `other`.
            'named_product_ids' => array_column(
                array_slice($this->rankedByPrincipal($products), 0, self::OUTSTANDING_SHARE_NAMED),
                'product_id',
            ),
            'other' => $this->otherProductsShare($products, $grandOutstandingPrincipal),
            'totals' => [
                'product_count' => count($products),
                'loan_count' => $grandLoanCount,
                'total_released' => round($grandReleased, 2),
                'total_outstanding' => round($grandTotalOutstanding, 2),
                'outstanding' => round($grandRemainingPrincipal + $grandInsurance, 2),
                'outstanding_principal' => round($grandOutstandingPrincipal, 2),
                'avg_interest_rate' => $grandLoanCount > 0 ? round($weightedRate / $grandLoanCount, self::RATE_SCALE) : 0.0,
                'overdue_amount' => round($grandOverdue, 2),
                'at_risk_amount' => round($grandAtRisk, 2),
                'par_ratio' => $grandOutstandingPrincipal > 0
                    ? round($grandAtRisk / $grandOutstandingPrincipal * 100, 2)
                    : 0.0,
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * The products past the self::OUTSTANDING_SHARE_NAMED largest by unpaid
     * principal, as one row, so a product share chart names the largest and
     * shows the rest as "Other" without adding anything up itself. Products
     * with nothing owed are in neither. Ranked by `outstanding_principal`,
     * then name, then id.
     *
     * @param  list<array<string, mixed>>  $products
     * @return array{product_count: int, product_ids: list<int>, loan_count: int, outstanding_principal: float, total_outstanding: float, outstanding_share: float|null}
     */
    private function otherProductsShare(array $products, float $grandOutstandingPrincipal): array
    {
        $rest = array_slice($this->rankedByPrincipal($products), self::OUTSTANDING_SHARE_NAMED);
        $principal = self::sumOfFigures(array_column($rest, 'outstanding_principal'));

        return [
            'product_count' => count($rest),
            'product_ids' => array_column($rest, 'product_id'),
            'loan_count' => array_sum(array_column($rest, 'loan_count')),
            'outstanding_principal' => $principal,
            'total_outstanding' => self::sumOfFigures(array_column($rest, 'total_outstanding')),
            'outstanding_share' => self::sharePercent($principal, $grandOutstandingPrincipal),
        ];
    }

    /**
     * The products with unpaid principal, largest first, then by name and id.
     *
     * @param  list<array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function rankedByPrincipal(array $products): array
    {
        $owing = array_values(array_filter($products, fn (array $product): bool => $product['outstanding_principal'] > 0));

        usort($owing, fn (array $a, array $b): int => [$b['outstanding_principal'], $a['product_name'], $a['product_id']]
            <=> [$a['outstanding_principal'], $b['product_name'], $b['product_id']]);

        return $owing;
    }

    // ── Officer / Branch Performance ─────────────────────────────────────

    /**
     * Production and portfolio quality per account officer, mirrored by branch.
     *
     * Two different clocks, deliberately:
     *  - `released_*`, `collected` and `insurance_collected` are PERIOD figures
     *    (`date_from`/`date_to`, unbounded when omitted, as in
     *    incomeReport()/disbursementReport()). `collected` leaves out the
     *    insurance premium payments collected, which is `insurance_collected`.
     *  - `outstanding*`, `overdue_amount`, `at_risk_amount`, `par_ratio` and
     *    `active_borrowers` are POINT-IN-TIME over the officer's WHOLE book.
     *    Date-scoping the portfolio would hide the book an officer actually
     *    carries and make the report useless for a monthly review.
     *
     * Loans with no `account_officer_id` are reported as a single "Unassigned"
     * row rather than dropped, so the rows still reconcile to the portfolio.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function performance(array $filters): array
    {
        $byOfficer = $this->performanceRows($filters, 'officer');
        $byBranch = $this->performanceRows($filters, 'branch');

        // The money and release counts sum exactly: every loan is in one officer
        // row ("Unassigned" included) and one branch row. PAR and
        // active_borrowers have no total; a ratio and a distinct count do not
        // add up.
        $columns = [
            'released_count' => 'count',
            'released_amount' => 'money',
            'collected' => 'money',
            'insurance_collected' => 'money',
            'total_outstanding' => 'money',
            'outstanding_principal' => 'money',
            'outstanding' => 'money',
            'overdue_amount' => 'money',
        ];
        $officerTotals = self::columnTotals($byOfficer, $columns);

        return [
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
            'as_of_date' => Carbon::today()->toDateString(),
            'par_threshold_days' => self::PAR_THRESHOLD_DAYS,
            'totals' => $officerTotals,
            'by_officer' => $byOfficer,
            'by_officer_totals' => $officerTotals,
            'by_branch' => $byBranch,
            'by_branch_totals' => self::columnTotals($byBranch, $columns),
            'note' => 'Released and collected figures cover the selected dates, and collected leaves out the insurance premium, which is counted separately. Outstanding, overdue, at-risk and active member figures are as of today, over the whole book.',
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * One grouped aggregate, run once per dimension.
     *
     * @param  array<string, mixed>  $filters
     * @param  'officer'|'branch'  $dimension
     * @return array<int, array<string, mixed>>
     */
    private function performanceRows(array $filters, string $dimension): array
    {
        $today = Carbon::today();
        $parCutoff = $today->copy()->subDays(self::PAR_THRESHOLD_DAYS);
        $branchIds = self::branchScope($filters);
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;

        // `1 = 1` when no period was given: every released loan counts as
        // production, matching incomeReport()'s unbounded behaviour.
        $releasedInPeriod = '1 = 1';
        $releasedBindings = [];
        // Whole Manila days, the same bounds as every other report's
        // `released_at` filter (decision 5c). These sit inside a CASE in the
        // SELECT, not in the WHERE, so they decide which loans count as
        // production but no index serves them; the bare comparison is for
        // the day bound, not for speed.
        if ($dateFrom !== null) {
            $releasedInPeriod .= ' AND loans.released_at >= ?';
            $releasedBindings[] = self::dayStart($dateFrom);
        }
        if ($dateTo !== null) {
            $releasedInPeriod .= ' AND loans.released_at < ?';
            $releasedBindings[] = self::nextDayStart($dateTo);
        }

        $collectedInPeriod = DB::table('repayments')
            ->where('status', 'posted')
            ->when($dateFrom, fn ($q, $d) => $q->where('payment_date', '>=', self::filterDay($d)))
            ->when($dateTo, fn ($q, $d) => $q->where('payment_date', '<=', self::filterDay($d)))
            ->groupBy('loan_id')
            // The insurance premium a payment collected first is held for the
            // insurer, not loan collection: left out of `collected` (as Daily
            // Collection and Collection Efficiency do) and stated on its own.
            ->selectRaw('loan_id, COALESCE(SUM(amount_paid - insurance_applied), 0) as collected, COALESCE(SUM(insurance_applied), 0) as insurance_collected, COUNT(*) as payment_count');

        $collectible = implode(', ', array_fill(0, count(Loan::COLLECTIBLE_STATUSES), '?'));

        $dimensionSelect = $dimension === 'officer'
            ? "loans.account_officer_id as dimension_id,
               CONCAT(COALESCE(users.first_name, ''), ' ', COALESCE(users.last_name, '')) as dimension_name"
            : 'branches.id as dimension_id, branches.name as dimension_name';

        $query = DB::table('loans')
            ->leftJoinSub(
                $this->loanScheduleTotals($today, $parCutoff),
                'schedule_totals',
                'schedule_totals.loan_id',
                '=',
                'loans.id',
            )
            ->leftJoinSub($collectedInPeriod, 'repayment_totals', 'repayment_totals.loan_id', '=', 'loans.id')
            ->whereIn('loans.status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches($branchIds, 'loans.branch_id'))
            ->tap(LoanScope::fromFilters($filters)->loans());

        if ($dimension === 'officer') {
            $query->leftJoin('users', 'users.id', '=', 'loans.account_officer_id')
                ->groupBy('loans.account_officer_id', 'users.first_name', 'users.last_name');
        } else {
            $query->join('branches', 'branches.id', '=', 'loans.branch_id')
                ->groupBy('branches.id', 'branches.name');
        }

        $rows = $query->selectRaw(
            $dimensionSelect.',
            COUNT(loans.id) as loan_count,
            SUM(CASE WHEN '.$releasedInPeriod.' THEN 1 ELSE 0 END) as released_count,
            COALESCE(SUM(CASE WHEN '.$releasedInPeriod.' THEN loans.principal_amount ELSE 0 END), 0) as released_amount,
            COALESCE(SUM(repayment_totals.collected), 0) as collected,
            COALESCE(SUM(repayment_totals.insurance_collected), 0) as insurance_collected,
            COALESCE(SUM(repayment_totals.payment_count), 0) as payment_count,
            COALESCE(SUM(schedule_totals.remaining_principal), 0) as remaining_principal,
            COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN schedule_totals.remaining_principal END), 0) as outstanding_principal,
            COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN COALESCE(schedule_totals.remaining_total, 0) + GREATEST(loans.insurance_remaining_balance, 0) END), 0) as total_outstanding,
            COALESCE(SUM(loans.insurance_remaining_balance), 0) as insurance_remaining,
            COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') THEN schedule_totals.overdue_amount END), 0) as overdue_amount,
            COALESCE(SUM(CASE WHEN loans.status IN ('.$collectible.') AND schedule_totals.is_at_risk = 1 THEN schedule_totals.remaining_principal ELSE 0 END), 0) as at_risk_amount,
            COUNT(DISTINCT CASE WHEN loans.status IN ('.$collectible.') THEN loans.borrower_id END) as active_borrowers',
            [...$releasedBindings, ...$releasedBindings, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES, ...Loan::COLLECTIBLE_STATUSES],
        )
            ->orderByRaw('released_amount DESC')
            ->get();

        if ($dimension === 'branch') {
            $rows = $this->withEveryBranch($rows, $branchIds);
        }

        return $rows->map(function ($row) use ($dimension) {
            // The deprecated alias keeps every ever-released loan (round fz);
            // PAR is over the collectible loans' unpaid principal (one basis,
            // Arvin 2026-11-19).
            $remainingPrincipal = round((float) $row->remaining_principal, 2);
            $collectiblePrincipal = round((float) $row->outstanding_principal, 2);
            $atRisk = round((float) $row->at_risk_amount, 2);
            $name = trim((string) $row->dimension_name);

            $identity = $dimension === 'officer'
                ? [
                    'account_officer_id' => $row->dimension_id !== null ? (int) $row->dimension_id : null,
                    // Never dropped: a loan with no officer is still portfolio.
                    'account_officer_name' => $row->dimension_id !== null && $name !== '' ? $name : 'Unassigned',
                ]
                : [
                    'branch_id' => (int) $row->dimension_id,
                    'branch_name' => $name,
                ];

            return array_merge($identity, [
                'loan_count' => (int) $row->loan_count,
                'released_count' => (int) $row->released_count,
                'released_amount' => round((float) $row->released_amount, 2),
                'collected' => round((float) $row->collected, 2),
                'insurance_collected' => round((float) $row->insurance_collected, 2),
                'payment_count' => (int) $row->payment_count,
                // Everything owed and the unpaid principal on the collectible
                // loans, as on the loan pages.
                'total_outstanding' => round((float) $row->total_outstanding, 2),
                'outstanding_principal' => round((float) $row->outstanding_principal, 2),
                // Deprecated alias: principal plus premium.
                'outstanding' => round($remainingPrincipal + (float) $row->insurance_remaining, 2),
                'overdue_amount' => round((float) $row->overdue_amount, 2),
                'at_risk_amount' => $atRisk,
                // Whole percent, e.g. 12.5 means 12.5%.
                'par_ratio' => $collectiblePrincipal > 0 ? round($atRisk / $collectiblePrincipal * 100, 2) : 0.0,
                'active_borrowers' => (int) $row->active_borrowers,
            ]);
        })->values()->all();
    }

    /**
     * The Performance branch rows with every active branch added as a zero
     * row (decision 5c), after the branches that have loans, which keep the
     * report's released-amount order.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function withEveryBranch(Collection $rows, ?array $branchIds): Collection
    {
        $listed = $rows->map(fn (object $row) => (int) $row->dimension_id)->all();

        $zeroRows = $this->breakdownBranches($branchIds, $listed)
            ->reject(fn (object $branch) => in_array($branch->id, $listed, true))
            ->map(fn (object $branch) => (object) [
                'dimension_id' => $branch->id,
                'dimension_name' => $branch->name,
                'loan_count' => 0,
                'released_count' => 0,
                'released_amount' => 0,
                'collected' => 0,
                'insurance_collected' => 0,
                'payment_count' => 0,
                'remaining_principal' => 0,
                'outstanding_principal' => 0,
                'total_outstanding' => 0,
                'insurance_remaining' => 0,
                'overdue_amount' => 0,
                'at_risk_amount' => 0,
                'active_borrowers' => 0,
            ]);

        return $rows->concat($zeroRows)->values();
    }

    // ── Loan Loss Provisioning ───────────────────────────────────────────

    /**
     * Required allowance for probable losses, by aging bucket.
     *
     * The bucket amounts come from agingReport() rather than a second set of
     * boundary arithmetic, so the disjoint 1–30 / 31–60 / 61–90 / 90+
     * definitions documented there can never drift out from under this report.
     *
     * `principal_basis` is the allowance posting's own base beside it
     * (decision 12): AllowanceCalculator's figures for the same date and
     * branch scope, each loan's outstanding principal in the bucket of its
     * oldest unpaid instalment, in pesos converted once from centavos.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function provisioning(array $filters): array
    {
        $aging = $this->agingReport($filters);
        $principalBasis = app(AllowanceCalculator::class)->principalBasis(
            $this->resolveAsOfDate($filters)->toDateString(),
            self::branchScope($filters),
        );

        $buckets = [];
        $requiredAllowance = 0.0;

        foreach (self::PROVISION_RATES as $key => $rate) {
            $amount = round((float) ($aging['buckets'][$key]['amount'] ?? 0), 2);
            $allowance = round($amount * $rate, 2);
            $requiredAllowance = round($requiredAllowance + $allowance, 2);

            $buckets[$key] = [
                'amount' => $amount,
                'count' => (int) ($aging['buckets'][$key]['count'] ?? 0),
                'rate' => $rate,
                // Whole percent, e.g. 5.0 means 5%.
                'rate_percent' => round($rate * 100, 2),
                'required_allowance' => $allowance,
            ];
        }

        $totalOverdue = round((float) ($aging['total']['amount'] ?? 0), 2);

        return [
            'as_of_date' => $aging['as_of_date'],
            'buckets' => $buckets,
            'totals' => [
                'amount' => $totalOverdue,
                // Distinct delinquent LOANS, taken from agingReport(): a loan
                // late in two buckets is one delinquent loan, so this is not
                // the sum of the bucket counts.
                'count' => (int) ($aging['total']['count'] ?? 0),
                'required_allowance' => $requiredAllowance,
                // Whole percent, e.g. 12.5 means 12.5%.
                'effective_rate' => $totalOverdue > 0
                    ? round($requiredAllowance / $totalOverdue * 100, 2)
                    : 0.0,
            ],
            'rates' => self::PROVISION_RATES,
            // Printed to users as is (the Provisioning report's note), so words only.
            'policy_note' => "The provisioning rates are the cooperative's policy, not a figure worked out from the data; each cooperative's board may set its own.",
            'generated_at' => now()->toDateTimeString(),
            'principal_basis' => $principalBasis,
        ];
    }

    // ── Share Capital ────────────────────────────────────────────────────

    /**
     * Share capital movement for a period, with opening and closing balances.
     *
     * `closing_balance` is computed as `opening + credits - debits` from the
     * already-rounded components, so the identity holds exactly at two
     * decimals and is a genuine invariant a test can assert.
     *
     * `date_from` is optional: omit it and the period runs from inception, in
     * which case `opening_balance` is 0. `branch_id` is honoured through the
     * branch each row posted in (BranchAttribution; a row not yet attributed
     * counts in its member's branch) and is applied identically to every
     * figure below.
     *
     * `by_member` names every member and their balance, so one call to this
     * report would otherwise hand the complete membership roster to any role
     * holding `reports:view` — which is all of them, down to `collector` and
     * `viewer`. It is therefore surfaced only to callers the controller has
     * confirmed hold `reports:export`; everyone else gets the identical
     * aggregate figures plus a `by_member_omitted` block saying why the roster
     * is missing, so the UI can explain itself instead of rendering an empty
     * table. The member list is still computed either way — `member_count` is
     * an aggregate and must not change with the caller's permissions.
     *
     * $includeMembers defaults to FALSE so a future caller that forgets to
     * pass it fails closed.
     *
     * @param  array<string, mixed>  $filters
     * @param  bool  $includeMembers  Caller holds `reports:export`; authorised by the controller, never read from the request.
     * @return array<string, mixed>
     */
    public function shareCapital(array $filters, bool $includeMembers = false): array
    {
        [$from, $to] = $this->resolveOpenEndedRange($filters);
        $fromDate = $from?->toDateString();
        $toDate = $to->toDateString();
        $branchIds = self::branchScope($filters);

        $ledger = fn () => DB::table('share_capital_ledger')
            ->tap(BranchAttribution::shareCapitalInBranches($branchIds));

        $opening = $fromDate === null ? 0.0 : round((float) $ledger()
            ->where('date', '<', $fromDate)
            ->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) as balance')
            ->value('balance'), 2);

        $period = $ledger()
            ->when($fromDate, fn ($q, $d) => $q->where('date', '>=', self::filterDay($d)))
            ->where('date', '<=', $toDate)
            ->selectRaw('
                COUNT(*) as entry_count,
                COUNT(DISTINCT borrower_id) as members_with_activity,
                COALESCE(SUM(credit), 0) as credits,
                COALESCE(SUM(debit), 0) as debits
            ')
            ->first();

        $credits = round((float) ($period->credits ?? 0), 2);
        $debits = round((float) ($period->debits ?? 0), 2);
        $closing = round($opening + $credits - $debits, 2);

        $members = $this->shareCapitalByMember($fromDate, $toDate, $branchIds);
        $byMonth = $this->shareCapitalByMonth($fromDate, $toDate, $branchIds, $opening);

        return [
            'date_from' => $fromDate,
            'date_to' => $toDate,
            'branch_scope' => $branchIds !== null ? 'posted_branch' : 'organisation',
            'opening_balance' => $opening,
            'credits' => $credits,
            'debits' => $debits,
            'net_movement' => round($credits - $debits, 2),
            'closing_balance' => $closing,
            'entry_count' => (int) ($period->entry_count ?? 0),
            // Members still holding capital at date_to, not members who moved
            // during the period — those are `members_with_activity`.
            'member_count' => count(array_filter($members, fn ($m) => $m['closing_balance'] != 0.0)),
            'members_with_activity' => (int) ($period->members_with_activity ?? 0),
            'subscription' => $this->shareCapitalSubscription($branchIds, $closing),
            'by_month' => $byMonth,
            'by_month_totals' => self::columnTotals($byMonth, [
                'credits' => 'money',
                'debits' => 'money',
                'net_movement' => 'money',
            ]),
            // Null, not [] — an empty array would assert there are no members,
            // which is a different and false statement.
            'by_member' => $includeMembers ? $members : null,
            // Withheld with the rows it totals.
            'by_member_totals' => $includeMembers ? self::columnTotals($members, [
                'opening_balance' => 'money',
                'credits' => 'money',
                'debits' => 'money',
                'closing_balance' => 'money',
            ]) : null,
            'by_member_omitted' => $includeMembers ? null : [
                'reason' => 'permission_required',
                'required_permission' => 'reports:export',
                'message' => 'Per-member share capital holdings are limited to roles that can export reports. Every aggregate figure in this report is complete and unaffected.',
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Subscribed vs paid-in.
     *
     * `share_capital_pledges.amount` is a PER-SCHEDULE commitment (the 15th,
     * the 30th, or both) — not a lump-sum subscription — so it must not be
     * netted against paid-in capital. Borrower::booted() creates a pledge row
     * for every borrower, so only rows with a non-zero amount count as an
     * actual subscription.
     *
     * Member-scoped: an applicant who typed a pledge amount on the public
     * registration form has subscribed to nothing until the co-op approves the
     * registration, so `pending` and `rejected` borrowers are excluded. The
     * member and branch filters share one subquery.
     *
     * @return array<string, mixed>
     */
    private function shareCapitalSubscription(?array $branchIds, float $paidIn): array
    {
        $pledges = fn () => DB::table('share_capital_pledges')
            ->whereIn(
                'share_capital_pledges.borrower_id',
                DB::table('borrowers')
                    ->whereNotIn('status', Borrower::NON_MEMBER_STATUSES)
                    ->tap(self::inBranches($branchIds, 'branch_id'))
                    ->select('id'),
            );

        $totals = $pledges()
            ->where('amount', '>', 0)
            ->selectRaw('
                COUNT(*) as pledged_member_count,
                COALESCE(SUM(amount), 0) as total_subscribed_per_period,
                COALESCE(SUM(CASE WHEN auto_credit = 1 THEN 1 ELSE 0 END), 0) as auto_credit_member_count
            ')
            ->first();

        $bySchedule = $pledges()
            ->where('amount', '>', 0)
            ->groupBy('schedule')
            ->selectRaw('schedule, COUNT(*) as member_count, COALESCE(SUM(amount), 0) as amount')
            ->get()
            ->map(fn ($row) => [
                'schedule' => $row->schedule,
                'member_count' => (int) $row->member_count,
                'amount' => round((float) $row->amount, 2),
            ])->values()->all();

        return [
            'pledged_member_count' => (int) ($totals->pledged_member_count ?? 0),
            'auto_credit_member_count' => (int) ($totals->auto_credit_member_count ?? 0),
            'total_subscribed_per_period' => round((float) ($totals->total_subscribed_per_period ?? 0), 2),
            'total_paid_in' => $paidIn,
            'by_schedule' => $bySchedule,
            'note' => 'Total subscribed per period is the sum of per-schedule pledges (15th / 30th / both), not a lump-sum subscription, so it is not directly comparable to total paid in.',
        ];
    }

    /**
     * Per-member holdings, deliberately NOT member-scoped.
     *
     * Unlike the pledge-driven blocks, this aggregates `share_capital_ledger`,
     * so a `pending` or `rejected` borrower can only appear here if real money
     * was actually posted against them — a genuine state in this data model,
     * not a phantom row.
     *
     * Do not "complete" the member filter here. `opening_balance`, `credits`,
     * `debits`, `closing_balance` and `by_month` all count that same money;
     * dropping the rows from `by_member` alone would leave the detail table no
     * longer summing to the report's own total and break reconciliation.
     *
     * @return array<int, array<string, mixed>>
     */
    private function shareCapitalByMember(?string $fromDate, string $toDate, ?array $branchIds): array
    {
        $beforePeriod = $fromDate === null ? '1 = 0' : 'share_capital_ledger.date < ?';
        $inPeriod = $fromDate === null ? '1 = 1' : 'share_capital_ledger.date >= ?';
        $bindings = $fromDate === null ? [] : [$fromDate, $fromDate, $fromDate];

        return DB::table('share_capital_ledger')
            ->join('borrowers', 'borrowers.id', '=', 'share_capital_ledger.borrower_id')
            ->tap(BranchAttribution::shareCapitalInBranches($branchIds))
            ->where('share_capital_ledger.date', '<=', $toDate)
            ->groupBy(
                'borrowers.id',
                'borrowers.borrower_code',
                'borrowers.first_name',
                'borrowers.middle_name',
                'borrowers.last_name',
                'borrowers.suffix',
            )
            ->selectRaw(
                'borrowers.id as borrower_id,
                borrowers.borrower_code,
                borrowers.first_name,
                borrowers.middle_name,
                borrowers.last_name,
                borrowers.suffix,
                COALESCE(SUM(CASE WHEN '.$beforePeriod.' THEN share_capital_ledger.credit - share_capital_ledger.debit ELSE 0 END), 0) as opening_balance,
                COALESCE(SUM(CASE WHEN '.$inPeriod.' THEN share_capital_ledger.credit ELSE 0 END), 0) as credits,
                COALESCE(SUM(CASE WHEN '.$inPeriod.' THEN share_capital_ledger.debit ELSE 0 END), 0) as debits',
                $bindings,
            )
            ->orderByRaw('opening_balance + credits - debits DESC')
            ->orderBy('borrowers.id')
            ->get()
            ->map(function ($row) {
                $opening = round((float) $row->opening_balance, 2);
                $credits = round((float) $row->credits, 2);
                $debits = round((float) $row->debits, 2);

                return [
                    'borrower_id' => (int) $row->borrower_id,
                    'borrower_code' => $row->borrower_code,
                    'full_name' => collect([$row->first_name, $row->middle_name, $row->last_name, $row->suffix])
                        ->filter()->implode(' '),
                    'opening_balance' => $opening,
                    'credits' => $credits,
                    'debits' => $debits,
                    'net_movement' => round($credits - $debits, 2),
                    'closing_balance' => round($opening + $credits - $debits, 2),
                ];
            })->values()->all();
    }

    /**
     * Month-by-month movement with a running closing balance seeded from the
     * opening balance, so the last bucket's closing equals the report's.
     *
     * @return array<int, array<string, mixed>>
     */
    private function shareCapitalByMonth(?string $fromDate, string $toDate, ?array $branchIds, float $opening): array
    {
        $monthly = DB::table('share_capital_ledger')
            ->tap(BranchAttribution::shareCapitalInBranches($branchIds))
            ->when($fromDate, fn ($q, $d) => $q->where('date', '>=', self::filterDay($d)))
            ->where('date', '<=', $toDate)
            ->groupByRaw("DATE_FORMAT(date, '%Y-%m')")
            ->selectRaw("
                DATE_FORMAT(date, '%Y-%m') as period,
                COALESCE(SUM(credit), 0) as credits,
                COALESCE(SUM(debit), 0) as debits
            ")
            ->get()
            ->keyBy('period');

        // With no `date_from` the period runs from inception, so the span is
        // anchored on the earliest entry actually in scope.
        $earliest = $monthly->keys()->sort()->first();
        $from = $fromDate !== null
            ? Carbon::parse($fromDate)
            : ($earliest !== null ? Carbon::parse($earliest.'-01') : Carbon::parse($toDate));

        $running = $opening;

        return array_map(function (array $bucket) use ($monthly, &$running) {
            $credits = round((float) ($monthly->get($bucket['period'])->credits ?? 0), 2);
            $debits = round((float) ($monthly->get($bucket['period'])->debits ?? 0), 2);
            $running = round($running + $credits - $debits, 2);

            return array_merge($bucket, [
                'credits' => $credits,
                'debits' => $debits,
                'net_movement' => round($credits - $debits, 2),
                'closing_balance' => $running,
            ]);
        }, $this->monthBuckets($from, Carbon::parse($toDate)));
    }

    /**
     * A member's complete share capital statement — the printable behind the
     * Share Capital Certificate.
     *
     * Unpaginated on purpose: `GET /api/share-capital/ledger` caps `per_page`
     * at 100, and a certificate that stops at the hundredth entry is wrong.
     * Shaped on subsidiaryLedger(), with a running balance seeded from the
     * opening balance exactly as statementOfAccount() does.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function shareCapitalStatement(Borrower $borrower, array $filters = []): array
    {
        [$from, $to] = $this->resolveOpenEndedRange($filters);
        $fromDate = $from?->toDateString();
        $toDate = $to->toDateString();

        $opening = $fromDate === null ? 0.0 : round((float) DB::table('share_capital_ledger')
            ->where('borrower_id', $borrower->getKey())
            ->where('date', '<', $fromDate)
            ->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) as balance')
            ->value('balance'), 2);

        $rows = ShareCapitalLedger::query()
            ->with('createdByUser')
            ->where('borrower_id', $borrower->getKey())
            ->when($fromDate, fn ($q, $d) => $q->where('date', '>=', self::filterDay($d)))
            ->where('date', '<=', $toDate)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $running = $opening;
        $credits = 0.0;
        $debits = 0.0;

        $entries = $rows->map(function (ShareCapitalLedger $entry) use (&$running, &$credits, &$debits) {
            $credit = round((float) $entry->credit, 2);
            $debit = round((float) $entry->debit, 2);
            $credits = round($credits + $credit, 2);
            $debits = round($debits + $debit, 2);
            $running = round($running + $credit - $debit, 2);

            return [
                'id' => $entry->id,
                'date' => $entry->date->toDateString(),
                'reference' => $entry->reference,
                'description' => $entry->description,
                'debit' => $debit,
                'credit' => $credit,
                'running_balance' => $running,
                'posted_by' => $entry->createdByUser?->full_name,
            ];
        })->values()->all();

        $borrower->loadMissing('branch', 'shareCapitalPledge');
        $pledge = $borrower->shareCapitalPledge;

        return [
            'borrower' => [
                'id' => $borrower->getKey(),
                'borrower_code' => $borrower->borrower_code,
                'full_name' => $borrower->full_name,
                'address' => $borrower->address,
                'contact_number' => $borrower->contact_number,
                'branch_name' => $borrower->branch?->name,
            ],
            'date_from' => $fromDate,
            'date_to' => $toDate,
            'opening_balance' => $opening,
            'entries' => $entries,
            'totals' => [
                'entry_count' => count($entries),
                'credits' => $credits,
                'debits' => $debits,
                'net_movement' => round($credits - $debits, 2),
            ],
            'closing_balance' => round($opening + $credits - $debits, 2),
            // `totals.credits` and `totals.debits` under the names the
            // certificate reads beside `closing_balance`.
            'total_credit' => $credits,
            'total_debit' => $debits,
            'pledge' => $pledge === null ? null : [
                'amount' => round((float) $pledge->amount, 2),
                'schedule' => $pledge->schedule,
                'auto_credit' => (bool) $pledge->auto_credit,
            ],
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    // ── Shared query fragments ───────────────────────────────────────────

    /**
     * The branches a report covers (decision B2, least privilege): the one
     * `branch_id` filter when given (ReportController has already refused a
     * branch the caller can't see), else `branch_ids`, the caller's own
     * branches as BranchAccess::for() answers them. Null means every branch,
     * and only a caller holding `branches:view_all` gets it. An empty list
     * matches no rows.
     *
     * Fails closed: `branch_ids` must always be present (null included), so a
     * future caller that forgets to scope gets an exception, never the whole
     * organisation.
     *
     * @param  array<string, mixed>  $filters
     * @return list<int>|null
     *
     * @throws LogicException when `branch_ids` is missing
     */
    private static function branchScope(array $filters): ?array
    {
        if (! array_key_exists('branch_ids', $filters)) {
            throw new LogicException('Report filters must carry branch_ids (null only for branches:view_all).');
        }

        if (filled($filters['branch_id'] ?? null)) {
            return [(int) $filters['branch_id']];
        }

        if ($filters['branch_ids'] === null) {
            return null;
        }

        return array_values(array_map('intval', (array) $filters['branch_ids']));
    }

    /**
     * Narrow a query to rows whose $column is one of $branchIds, as a closure
     * for `tap()`. Unchanged when $branchIds is null (every branch).
     *
     * @param  list<int>|null  $branchIds
     */
    private static function inBranches(?array $branchIds, string $column): Closure
    {
        return fn ($query) => $branchIds === null ? $query : $query->whereIn($column, $branchIds);
    }

    /**
     * Narrow a query on a table with a `loan` relation to rows whose loan is
     * in one of $branchIds, as a closure for `tap()`. Unchanged when
     * $branchIds is null.
     *
     * @param  list<int>|null  $branchIds
     */
    private static function loanInBranches(?array $branchIds, ?LoanScope $scope = null): Closure
    {
        $scope ??= LoanScope::none();

        return fn ($query) => $branchIds === null && $scope->productId === null && $scope->officerId === null
            ? $query
            : $query->whereHas('loan', fn ($lq) => $lq
                ->when($branchIds !== null, fn ($bq) => $bq->whereIn('branch_id', $branchIds))
                ->tap($scope->loans()));
    }

    /**
     * Constraint for loans that have ever been released, honouring `branch_id`.
     *
     * Extracted so BOTH sides of a collection ratio can be scoped through the
     * SAME closure. Filtering only the denominator by loan status or branch is
     * how the collection rate ends up above 100%: payments counted against
     * amounts that were never in the total due.
     */
    private function releasedLoanScope(?array $branchIds, ?LoanScope $scope = null): Closure
    {
        return fn ($q) => $q
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->tap(self::inBranches($branchIds, 'branch_id'))
            ->tap(($scope ?? LoanScope::none())->loans());
    }

    /**
     * Per-loan schedule aggregate — remaining principal, overdue amount and an
     * at-risk flag — as ONE ROW PER LOAN.
     *
     * Always joined as a derived table (`leftJoinSub`), never directly:
     * joining `amortization_schedules` straight onto `loans` multiplies every
     * loan-level column by the schedule count, which is the bug
     * balanceSummaryByBranch() already had to fix once.
     *
     * Both lateness tests below — `overdue_amount` against $today and
     * `is_at_risk` against $parCutoff — are struck from the bare `due_date`,
     * and deliberately NOT through AmortizationSchedule::pastGraceSql(). This
     * is the third site under the same decision as the aging buckets in
     * overdueScheduleQuery() and the PAR numerator in loanBalanceSummary():
     * prudential portfolio-quality figures are conventionally measured from the
     * due date, so honouring grace here would move reported portfolio quality.
     * That is a provisioning decision, recorded rather than made — do not
     * "finish the job" by making this one grace-aware on its own.
     *
     * Note this is the easiest of the three to change by accident, because the
     * comparison is buried in raw SQL as two bare `due_date < ?` fragments
     * rather than in a named query method.
     */
    private function loanScheduleTotals(Carbon $today, Carbon $parCutoff): QueryBuilder
    {
        $unpaid = AmortizationSchedule::UNPAID_STATUSES;
        $placeholders = implode(', ', array_fill(0, count($unpaid), '?'));

        return DB::table('amortization_schedules')
            ->groupBy('loan_id')
            ->selectRaw(
                'loan_id,
                SUM('.AmortizationSchedule::remainingPrincipalSql().') as remaining_principal,
                SUM('.AmortizationSchedule::remainingTotalSql().') as remaining_total,
                SUM(CASE WHEN status IN ('.$placeholders.') AND due_date < ? THEN '.AmortizationSchedule::remainingTotalSql().' ELSE 0 END) as overdue_amount,
                MAX(CASE WHEN status IN ('.$placeholders.') AND due_date < ? THEN 1 ELSE 0 END) as is_at_risk',
                [...$unpaid, $today->toDateString(), ...$unpaid, $parCutoff->toDateString()],
            );
    }

    /**
     * Every calendar month a range touches, clamped to the range at both ends
     * so the first and last buckets never claim days outside the period.
     *
     * @return array<int, array{period: string, label: string, date_from: string, date_to: string}>
     */
    private function monthBuckets(Carbon $from, Carbon $to): array
    {
        $buckets = [];
        $cursor = $from->copy()->startOfMonth();
        $last = $to->copy()->startOfMonth();

        while ($cursor->lte($last)) {
            $start = $cursor->copy()->startOfMonth();
            $end = $cursor->copy()->endOfMonth();

            $buckets[] = [
                'period' => $cursor->format('Y-m'),
                'label' => $cursor->format('M Y'),
                'date_from' => ($start->lt($from) ? $from : $start)->toDateString(),
                'date_to' => ($end->gt($to) ? $to : $end)->toDateString(),
            ];

            $cursor->addMonth();
        }

        return $buckets;
    }

    /**
     * A period whose START may legitimately be open.
     *
     * Unlike resolveDateRange(), which defaults both ends to today, the share
     * capital reports treat a missing `date_from` as "since inception" — that
     * is what makes the opening balance zero and the closing balance the
     * member's whole holding.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: ?Carbon, 1: Carbon}
     */
    private function resolveOpenEndedRange(array $filters): array
    {
        $to = $this->resolveAsOfDate($filters);
        $from = ! empty($filters['date_from'])
            ? Carbon::parse($filters['date_from'])->startOfDay()
            : null;

        // Same swap guard as resolveDateRange(): `as_of_date` can be older than
        // `date_from`, which validation does not cross-check.
        return $from !== null && $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    // ── Filter resolution ────────────────────────────────────────────────

    /**
     * A report date filter's day as `Y-m-d`, the form whereDate() compares a
     * date against. ReportController::reportFilters() has already validated
     * it as a date.
     *
     * The date filters below compare columns to this directly instead of
     * wrapping them in DATE(), which stops an index serving the range. On a
     * DATE column (`payment_date`, `share_capital_ledger.date`) the plain
     * comparison is the same comparison. On a DATETIME/TIMESTAMP column
     * (`released_at`, `created_at`) dayStart() and nextDayStart() turn it into
     * the same whole-day range.
     */
    private static function filterDay(string|DateTimeInterface $date): string
    {
        return Carbon::parse($date)->toDateString();
    }

    /**
     * Midnight at the start of the day, for a DATETIME/TIMESTAMP column:
     * `col >= dayStart(D)` selects what whereDate(col, '>=', D) did, and
     * `col < dayStart(D)` what whereDate(col, '<', D) did.
     */
    private static function dayStart(string|DateTimeInterface $date): string
    {
        return self::filterDay($date).' 00:00:00';
    }

    /**
     * Midnight at the start of the NEXT day, for a DATETIME/TIMESTAMP column:
     * `col < nextDayStart(D)` selects what whereDate(col, '<=', D) did, every
     * moment of D up to and including 23:59:59.
     */
    private static function nextDayStart(string|DateTimeInterface $date): string
    {
        return Carbon::parse(self::filterDay($date))->addDay()->toDateString().' 00:00:00';
    }

    /**
     * The date a point-in-time report is run "as of".
     *
     * The reports page sends `date_from`/`date_to`; `as_of_date` and `date` are
     * the original single-date parameters and still work.
     */
    public function resolveAsOfDate(array $filters): Carbon
    {
        foreach (['date_to', 'as_of_date', 'date'] as $key) {
            if (! empty($filters[$key])) {
                return Carbon::parse($filters[$key])->startOfDay();
            }
        }

        return Carbon::today();
    }

    /**
     * Resolve a reporting period from whichever parameters the caller sent.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveDateRange(array $filters): array
    {
        $legacy = ! empty($filters['date']) ? Carbon::parse($filters['date'])->startOfDay() : null;

        $from = ! empty($filters['date_from'])
            ? Carbon::parse($filters['date_from'])->startOfDay()
            : ($legacy ?? Carbon::today());

        $to = ! empty($filters['date_to'])
            ? Carbon::parse($filters['date_to'])->startOfDay()
            : ($legacy ?? Carbon::today());

        return $to->lt($from) ? [$to, $from] : [$from, $to];
    }
}
