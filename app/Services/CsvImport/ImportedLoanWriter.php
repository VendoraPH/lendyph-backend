<?php

namespace App\Services\CsvImport;

use App\Models\Loan;
use App\Models\LoanProduct;
use App\Services\LoanTermSchedule;
use App\Services\Penalties\PenaltyTerms;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes an existing loan into Lendy: the one engine behind the Data Import
 * loans file (CsvImportProcessor::importLoanRow()) and the Add Existing Loan
 * form (ExistingLoanEntry). The same figures make the same loan row and the
 * same schedule rows, whichever way they arrive.
 *
 * It computes nothing of its own: the schedule is LoanScheduleReconstructor's,
 * the penalty terms PenaltyTerms::forProduct()'s, the term
 * LoanTermSchedule::fromPeriodCount()'s.
 *
 * It writes only the loan and its schedule: no repayments, no journals, no
 * approval steps, no notifications. The caller holds the transaction, and
 * decides what to audit.
 */
final class ImportedLoanWriter
{
    public function __construct(private readonly LoanScheduleReconstructor $schedules = new LoanScheduleReconstructor) {}

    /**
     * Rebuild the loan's schedule from its figures. Writes nothing.
     */
    public function plan(ImportedLoanFigures $figures, LoanProduct $product): ImportedLoanPlan
    {
        return new ImportedLoanPlan($figures, $product, $this->schedules->reconstruct($figures->input));
    }

    /**
     * Write the loan and its schedule, inside the caller's transaction.
     *
     * @param  DateTimeInterface|string|null  $asOfDate  the date the figures are counted to
     *                                                   (`imported_arrears_baseline`)
     * @param  string|null  $loanAccountNumber  the quick entry's EXST- number
     *                                          (ExistingLoanNumbers::assign()); the
     *                                          loans file gives none
     *
     * @throws LogicException when the plan isn't writable (ImportedLoanPlan::isWritable())
     */
    public function write(
        ImportedLoanPlan $plan,
        int $borrowerId,
        ?int $branchId,
        ?int $createdBy,
        DateTimeInterface|string|null $asOfDate,
        ?string $loanAccountNumber = null,
    ): Loan {
        if (! $plan->isWritable()) {
            throw new LogicException('An existing loan is written only once its schedule is rebuilt and its fees fit its principal.');
        }

        $figures = $plan->figures;
        $input = $figures->input;
        $schedule = $plan->schedule;
        $product = $plan->product;
        $totalDeductions = $plan->totalDeductions();

        $loan = Loan::create([
            /*
             * The file's own number never goes in `loan_account_number`.
             * LoanService::release() issues the next LN- number from the
             * highest `loan_account_number`, read as `(int) substr(…, 3) + 1`;
             * an external number like `2023-0041` parked there yields 3, and
             * the next release collides with a number that already exists.
             * The loans file leaves it NULL. The quick entry stores its EXST-
             * number there (CRM task LLMP-1, D1): an `EXST-` value always
             * sorts below `LN-`, and reads as 0 if no LN- number exists yet,
             * so the LN- sequence carries on unchanged either way.
             */
            'loan_account_number' => $loanAccountNumber,
            'external_loan_no' => $figures->loanNo,
            /*
             * Where the coop's bookkeeping stops and ours starts. An imported
             * loan lands part-way through its life with due dates already
             * months old, so it is instantly overdue by every measure here —
             * but the penalties for those periods are already inside the
             * balances the coop handed over. Without this the night after an
             * import charges real members months of penalties twice.
             */
            'imported_arrears_baseline' => $asOfDate,
            'borrower_id' => $borrowerId,
            'loan_product_id' => $product->id,
            'branch_id' => $branchId,
            'interest_rate' => $input->interestRate,
            'interest_method' => $input->interestMethod,
            // From the PERIOD COUNT the reconstructor derived from the dates —
            // NOT the CSV's "Term in Months", which would corrupt every loan
            // that is not monthly — as the exact term that reproduces it.
            ...LoanTermSchedule::fromPeriodCount($schedule->term, $input->frequency),
            'frequency' => $input->frequency,
            'principal_amount' => self::pesos($input->principalCentavos),
            'purpose' => $figures->purpose,
            'start_date' => $input->dateReleased,
            'maturity_date' => $input->maturityDate,
            // ALWAYS an explicit array. A null here reads as "deductions unknown"
            // to every consumer, and the disclosure statement then has nothing to
            // itemise; an empty array says plainly that nothing was withheld.
            'deductions' => array_map(
                static fn (array $item): array => [
                    'name' => $item['name'],
                    'amount' => $item['amount'],
                    'type' => 'fixed',
                    'original_value' => $item['amount'],
                ],
                $figures->deductions,
            ),
            'total_deductions' => self::pesos($totalDeductions),
            'net_proceeds' => self::pesos($input->principalCentavos - $totalDeductions),
            ...PenaltyTerms::forProduct($product),
            'grace_period_days' => $product->grace_period_days,
            /*
             * `ongoing`, not `released`.
             *
             * RepaymentService flips released -> ongoing on the first payment,
             * so a live loan carrying part-paid periods is `ongoing` by
             * definition; an imported loan with any payment history that read
             * `released` would be a state the app never produces. Both are in
             * EVER_RELEASED_STATUSES and COLLECTIBLE_STATUSES, so reports agree
             * either way — but the loans screen's Current tab points at
             * `ongoing`, and that is where an operator expects to find a
             * migrated book.
             */
            'status' => 'ongoing',
            // The money genuinely did go out the door, on this date. Left null,
            // every disbursement and releases report would omit the coop's
            // entire existing portfolio. `released_by` stays null because no
            // user of this system released it.
            'released_at' => Carbon::parse($input->dateReleased)->startOfDay(),
            'created_by' => $createdBy,
            // Its principal ladder came from the exact engine
            // (LoanScheduleReconstructor::stubLoan()), so any rebuild matches.
            'schedule_rounding' => Loan::SCHEDULE_ROUNDING_EXACT,
            // The Data Import's record, whichever way it arrives: the loans
            // file or the Add Existing Loan quick entry (plan D1).
            'registration_source' => Loan::REGISTRATION_SOURCE_CSV_IMPORT,
        ]);

        $now = now();

        DB::table('amortization_schedules')->insert(array_map(
            static fn (array $period): array => $period + [
                'loan_id' => $loan->id,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $schedule->toScheduleRows(),
        ));

        return $loan;
    }

    /**
     * Fees withheld at release, each as integer centavos plus its peso string,
     * in the order the import lists them: Processing Fee, Service Fee, then the
     * other fee under its description ("Other Fee" when it has none). A blank
     * or zero fee is left out.
     *
     * They are deductions, not part of the schedule arithmetic: LoanService
     * keeps them in `deductions`/`total_deductions`/`net_proceeds` and never
     * nets them against principal, so neither does this.
     *
     * @return list<array{name: string, amount: string, centavos: int}>
     */
    public static function deductions(?int $processingFee, ?int $serviceFee, ?int $otherFee, mixed $otherFeeDetail): array
    {
        $items = [];

        foreach ([[$processingFee, 'Processing Fee'], [$serviceFee, 'Service Fee']] as [$centavos, $label]) {
            if ($centavos !== null && $centavos > 0) {
                $items[] = ['name' => $label, 'amount' => self::pesos($centavos), 'centavos' => $centavos];
            }
        }

        if ($otherFee !== null && $otherFee > 0) {
            $items[] = [
                'name' => is_string($otherFeeDetail) && $otherFeeDetail !== '' ? $otherFeeDetail : 'Other Fee',
                'amount' => self::pesos($otherFee),
                'centavos' => $otherFee,
            ];
        }

        return $items;
    }

    /**
     * Integer centavos to an exact decimal STRING.
     *
     * A string, never a float: handing Eloquent a float to write into a
     * decimal(12,2) reintroduces at the last step exactly the representation
     * error that holding centavos all the way through was meant to avoid.
     */
    public static function pesos(int $centavos): string
    {
        $sign = $centavos < 0 ? '-' : '';
        $absolute = abs($centavos);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
