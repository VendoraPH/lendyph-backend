<?php

namespace App\Services\ExistingLoans;

use App\Enums\TermUnit;
use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Models\Borrower;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\AuditLogService;
use App\Services\Billing\BillableEvents;
use App\Services\Billing\ExistingLoanBilling;
use App\Services\Branches\BranchWriteGuard;
use App\Services\Branches\MemberLock;
use App\Services\CsvImport\CsvRatePeriod;
use App\Services\CsvImport\ImportedLoanFigures;
use App\Services\CsvImport\ImportedLoanPlan;
use App\Services\CsvImport\ImportedLoanWriter;
use App\Services\CsvImport\LoanReconstructionInput;
use App\Services\CsvImport\LoanScheduleReconstructor;
use App\Services\CsvImport\ReconstructedPeriod;
use App\Services\CsvImport\RowNote;
use App\Services\LoanService;
use App\Services\LoanTermSchedule;
use App\Services\LoanWriteTransaction;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The Add Existing Loan quick entry (`POST /existing-loans/preview` and
 * `POST /existing-loans`): one existing loan typed in from the coop's own
 * records, written by the Data Import's own engine (ImportedLoanWriter), so it
 * is the same loan a one-row loans file makes for the same figures.
 *
 * Nothing here works out money of its own:
 * - the schedule is LoanScheduleReconstructor's, from the balances given;
 * - a blank maturity date or total interest is filled in by the release
 *   engine, LoanService::buildAmortizationPreview() on an unsaved loan
 *   carrying these terms, and its column totals
 *   (LoanService::withShareCapitalBuildUp()).
 *
 * The save writes the loan, its schedule, one audit row and one billable
 * event (ExistingLoanBilling). Never repayments, journals, approval steps or
 * notifications. The loan's number is the next EXST- number
 * (ExistingLoanNumbers, CRM task LLMP-1), given at the save's commit point;
 * the previous loan no. from the coop's records is optional (D5), and a
 * `loan_account_number` the client sends is never read (D6).
 */
final class ExistingLoanEntry
{
    public const FULLY_PAID = 'This loan is fully paid. Only loans with a balance can be added.';

    /** A collision on the previous loan no.'s unique index. */
    public const CONFLICT = 'Another loan with this previous loan no. was saved at the same moment. Reload and check the loan before trying again.';

    /** Any other save at the same moment: a lock wait, a deadlock, the EXST- series (review L2). */
    public const BUSY = 'Another existing loan was being saved at the same moment. Try again.';

    /** The unique index a racing save with the same Loan No. hits. */
    private const LOAN_NO_INDEX = 'loans_external_loan_no_unique';

    /**
     * A payment frequency's instalments in words, one and many.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PAYMENT_WORDS = [
        'daily' => ['daily payment', 'daily payments'],
        'weekly' => ['weekly payment', 'weekly payments'],
        'bi_weekly' => ['payment every 2 weeks', 'payments every 2 weeks'],
        'semi_monthly' => ['twice-a-month payment', 'twice-a-month payments'],
        'monthly' => ['monthly payment', 'monthly payments'],
    ];

    /**
     * Where each of LoanScheduleReconstructor's fields answers, by the form's
     * field names. A loan-wide failure answers on the loan amount.
     *
     * @var array<string, string>
     */
    private const FIELDS = [
        'loan_amount' => 'principal_amount',
        'principal_due' => 'principal_amount',
        'loan_balance' => 'principal_balance',
        'interest_amount' => 'interest_amount',
        'interest_due' => 'interest_amount',
        'interest_balance' => 'interest_balance',
        'maturity_date' => 'maturity_date',
        'term_in_months' => 'term_in_months',
    ];

    /** @var array<string, string> */
    private const METHOD_WORDS = [
        'straight' => 'Straight',
        'diminishing' => 'Diminishing',
        'upon_maturity' => 'Upon Maturity',
    ];

    /** @var array<string, string> */
    private const RATE_PERIOD_WORDS = [
        'daily' => 'per day',
        'weekly' => 'per week',
        'bi_weekly' => 'per 2 weeks',
        'semi_monthly' => 'per half-month',
        'monthly' => 'per month',
    ];

    /** @var array<string, string> */
    private const STATUS_WORDS = [
        'paid' => 'Paid',
        'partial' => 'Partly paid',
        'pending' => 'Unpaid',
    ];

    /**
     * ProductMappingResolver::boundsBreaches()'s names, in words.
     *
     * @var array<string, string>
     */
    private const BREACH_WORDS = [
        'amount_below_min' => 'the loan amount is below its minimum',
        'amount_above_max' => 'the loan amount is above its maximum',
        'term_below_min' => 'the term is shorter than its minimum',
        'term_above_max' => 'the term is longer than its maximum',
        'rate_below_min' => 'the interest rate is below its range',
        'rate_above_max' => 'the interest rate is above its range',
    ];

    public function __construct(
        private readonly LoanService $loans,
        private readonly BranchWriteGuard $branches,
        private readonly ExistingLoanBilling $billing,
        private readonly ExistingLoanNumbers $numbers,
        private readonly ImportedLoanWriter $writer = new ImportedLoanWriter,
        private readonly LoanScheduleReconstructor $schedules = new LoanScheduleReconstructor,
    ) {}

    /**
     * What the save would write. Writes nothing.
     *
     * @param  array<string, mixed>  $validated  ExistingLoanRequest's
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function preview(array $validated, User $user): array
    {
        $entry = $this->prepare($validated, $user);
        $plan = $entry['plan'];
        $input = $plan->figures->input;
        $schedule = $plan->schedule;
        $principalPaid = $input->principalCentavos - $input->balanceCentavos;
        $interestPaid = $input->interestCentavos - $input->interestBalanceCentavos;
        $totalDeductions = $plan->totalDeductions();
        $warnings = $this->warnings($plan, $entry['maturity_from_terms']);
        // The save's likely-duplicate check, shown before Save (review M1b).
        $duplicate = PossibleDuplicateLoan::find((int) $validated['borrower_id'], $input->dateReleased, $input->principalCentavos);

        if ($duplicate !== null) {
            $warnings[] = ['field' => PossibleDuplicateLoan::CODE, 'message' => PossibleDuplicateLoan::sentence($duplicate, $input->dateReleased, $input->principalCentavos)];
        }

        return [
            'interest_method' => $input->interestMethod,
            'interest_method_label' => self::METHOD_WORDS[$input->interestMethod] ?? $input->interestMethod,
            'interest_rate' => $input->interestRate,
            'interest_rate_period_label' => self::RATE_PERIOD_WORDS[CsvRatePeriod::forPaymentFrequency($input->frequency)] ?? '',
            'payment_frequency' => $input->frequency,
            'periods' => count($schedule->periods),
            'date_released' => $input->dateReleased,
            'maturity_date' => $input->maturityDate,
            'maturity_date_from_terms' => $entry['maturity_from_terms'],
            'interest_amount' => ImportedLoanWriter::pesos($input->interestCentavos),
            'interest_amount_from_terms' => $entry['interest_from_terms'],
            'as_of_date' => $entry['as_of_date'],
            'totals' => [
                'principal' => ImportedLoanWriter::pesos($input->principalCentavos),
                'interest' => ImportedLoanWriter::pesos($input->interestCentavos),
                'principal_paid' => ImportedLoanWriter::pesos($principalPaid),
                'interest_paid' => ImportedLoanWriter::pesos($interestPaid),
                'principal_balance' => ImportedLoanWriter::pesos($schedule->outstandingPrincipal()),
                'interest_balance' => ImportedLoanWriter::pesos($schedule->outstandingInterest()),
                'total_outstanding' => ImportedLoanWriter::pesos($schedule->outstandingPrincipal() + $schedule->outstandingInterest()),
            ],
            'deductions' => array_map(
                static fn (array $item): array => ['name' => $item['name'], 'amount' => $item['amount']],
                $plan->figures->deductions,
            ),
            'total_deductions' => ImportedLoanWriter::pesos($totalDeductions),
            'net_proceeds' => ImportedLoanWriter::pesos($input->principalCentavos - $totalDeductions),
            'schedule' => array_map(static fn (ReconstructedPeriod $period): array => [
                'period_number' => $period->periodNumber,
                'due_date' => $period->dueDate,
                'principal_due' => ImportedLoanWriter::pesos($period->principalDue),
                'interest_due' => ImportedLoanWriter::pesos($period->interestDue),
                'principal_paid' => ImportedLoanWriter::pesos($period->principalPaid),
                'interest_paid' => ImportedLoanWriter::pesos($period->interestPaid),
                'status' => $period->status,
                'status_label' => self::STATUS_WORDS[$period->status] ?? $period->status,
            ], $schedule->periods),
            'warnings' => $warnings,
            'possible_duplicate' => $duplicate === null ? null : [
                'code' => PossibleDuplicateLoan::CODE,
                'display_number' => $duplicate->displayNumber(),
                'message' => PossibleDuplicateLoan::sentence($duplicate, $input->dateReleased, $input->principalCentavos),
            ],
        ];
    }

    /**
     * Save the loan: the member's and branch's locks, then one transaction that
     * locks the member row, checks again what could have changed, writes
     * through ImportedLoanWriter and leaves one audit row.
     *
     * @param  array<string, mixed>  $validated  ExistingLoanRequest's
     *
     * @throws ValidationException|HttpResponseException
     */
    public function store(array $validated, User $user): Loan
    {
        return $this->holding($validated, $user, fn (Closure $write): Loan => LoanWriteTransaction::run($write, conflictMessage: self::BUSY));
    }

    /**
     * store() with an Idempotency-Key (review M1a): `$transaction` opens the
     * key's transaction (IdempotentWrite::run()) and runs the write it is
     * given inside it, holding the member's and branch's locks, so the key and
     * the loan commit together or not at all.
     *
     * @template TResult
     *
     * @param  array<string, mixed>  $validated  ExistingLoanRequest's
     * @param  Closure(Closure(): Loan): TResult  $transaction
     * @return TResult
     *
     * @throws ValidationException|HttpResponseException
     */
    public function storeWithin(array $validated, User $user, Closure $transaction): mixed
    {
        return $this->holding($validated, $user, $transaction);
    }

    /**
     * The checks before any lock, then the member's and branch's locks around
     * `$transaction`, which runs the write. A collision on the previous loan
     * no.'s unique index answers CONFLICT; any other concurrency error, BUSY.
     *
     * @template TResult
     *
     * @param  array<string, mixed>  $validated
     * @param  Closure(Closure(): Loan): TResult  $transaction
     * @return TResult
     */
    private function holding(array $validated, User $user, Closure $transaction): mixed
    {
        $entry = $this->prepare($validated, $user);
        $memberId = (int) $validated['borrower_id'];
        $saveAnyway = (bool) ($validated[PossibleDuplicateLoan::CONFIRM_FIELD] ?? false);

        try {
            return MemberLock::whileHeld($memberId, function () use ($entry, $memberId, $user, $saveAnyway, $transaction): mixed {
                $branchId = (int) Borrower::query()->whereKey($memberId)->value('branch_id');

                try {
                    return $this->branches->whileTakingNew($branchId, BranchWriteGuard::LOANS, fn (): mixed => $transaction(
                        fn (): Loan => $this->write($entry, $memberId, $branchId, $user, $saveAnyway),
                    ));
                } catch (ValidationException $refused) {
                    // The branch guard answers on `branch`; this form's member
                    // field is where its branch is chosen.
                    $errors = $refused->errors();

                    if (isset($errors['branch'])) {
                        throw ValidationException::withMessages(['borrower_id' => $errors['branch']]);
                    }

                    throw $refused;
                }
            });
        } catch (UniqueConstraintViolationException $raced) {
            if ($raced->index !== self::LOAN_NO_INDEX) {
                throw $raced;
            }

            throw LoanWriteTransaction::conflict(self::CONFLICT);
        }
    }

    /**
     * Inside the transaction: the member row first, then what could have
     * changed since the request was checked, then the write.
     *
     * @param  array{plan: ImportedLoanPlan, as_of_date: string}  $entry
     */
    private function write(array $entry, int $memberId, int $branchId, User $user, bool $saveAnyway): Loan
    {
        $member = Borrower::query()->whereKey($memberId)->lockForUpdate()
            ->first(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code', 'status', 'branch_id']);

        if ($member === null || $member->status !== 'active' || (int) $member->branch_id !== $branchId) {
            throw LoanWriteTransaction::conflict('This member changed while the loan was being saved. Reload and try again.');
        }

        $plan = $entry['plan'];
        LoanNumberDuplicates::refuse($plan->figures->loanNo, $user);

        // Under the member's lock, so two saves of the same loan can't both
        // miss each other (review M1b).
        $input = $plan->figures->input;
        $duplicate = PossibleDuplicateLoan::find($member->id, $input->dateReleased, $input->principalCentavos);

        if ($duplicate !== null && ! $saveAnyway) {
            throw PossibleDuplicateLoan::refusal($duplicate, $input->dateReleased, $input->principalCentavos);
        }

        // The commit point: every refusal is behind, so the number is used only
        // by a save that commits (a rollback takes it back).
        $number = $this->numbers->assign();

        $loan = AuditLogService::withoutModelAuditing(fn (): Loan => $this->writer->write(
            $plan,
            borrowerId: $member->id,
            branchId: $branchId,
            createdBy: $user->id,
            asOfDate: $entry['as_of_date'],
            loanAccountNumber: $number,
        ));

        $asOf = Carbon::parse($entry['as_of_date'])->format('M j, Y');
        $display = (string) $loan->displayNumber();

        AuditLogService::log(
            action: 'existing_loan_added',
            auditable: $loan,
            newValues: [
                'loan_account_number' => $loan->loan_account_number,
                'external_loan_no' => $loan->external_loan_no,
                'principal_amount' => $loan->principal_amount,
                'interest_amount' => ImportedLoanWriter::pesos($input->interestCentavos),
                'as_of_date' => $entry['as_of_date'],
                'principal_balance' => ImportedLoanWriter::pesos($input->balanceCentavos),
                'interest_balance' => ImportedLoanWriter::pesos($input->interestBalanceCentavos),
                ...($duplicate === null ? [] : ['saved_beside_possible_duplicate' => $duplicate->displayNumber()]),
            ],
            description: sprintf(
                'Existing loan %s%s added for %s (%s): Loan Amount %s, balances as of %s: principal %s, interest %s%s',
                $display,
                $loan->external_loan_no === null ? '' : " (previous loan no. {$loan->external_loan_no})",
                $member->full_name,
                $member->borrower_code,
                Money::format($input->principalCentavos),
                $asOf,
                Money::format($input->balanceCentavos),
                Money::format($input->interestBalanceCentavos),
                $duplicate === null ? '' : "; saved anyway beside possible duplicate {$duplicate->displayNumber()} (same member, date released and amount)",
            ),
            userId: $user->id,
        );

        // The quick entry is an Existing Loans registration too (plan §4).
        $this->billing->registered($loan, BillableEvents::CHANNEL_QUICK_ENTRY);

        return $loan;
    }

    /**
     * Everything both routes decide before anything is written.
     *
     * @param  array<string, mixed>  $validated
     * @return array{plan: ImportedLoanPlan, as_of_date: string, maturity_from_terms: bool, interest_from_terms: bool}
     *
     * @throws ValidationException
     */
    private function prepare(array $validated, User $user): array
    {
        $product = LoanProduct::query()->findOrFail((int) $validated['loan_product_id']);
        $loanNo = trim((string) ($validated['external_loan_no'] ?? ''));
        $loanNo = $loanNo === '' ? null : $loanNo;
        $frequency = (string) $validated['payment_frequency'];
        $rate = trim((string) $validated['interest_rate']);
        $principal = $this->requiredCentavos($validated, 'principal_amount');
        $dateReleased = (string) $validated['date_released'];
        $termInMonths = (int) $validated['term_in_months'];

        $maturity = $validated['maturity_date'] ?? null;
        $interest = $this->centavos($validated, 'interest_amount');
        $maturityGiven = $maturity !== null;

        if ($maturity === null || $interest === null) {
            $fromTerms = $this->fromTerms($product, $principal, $rate, $frequency, $termInMonths, $dateReleased);
            $maturityFromTerms = $maturity === null;
            $interestFromTerms = $interest === null;
            $maturity ??= $fromTerms['maturity_date'];
            $interest ??= $fromTerms['interest'];
        }

        $principalBalance = $this->requiredCentavos($validated, 'principal_balance');
        $interestBalance = $this->requiredCentavos($validated, 'interest_balance');
        $processingFee = $this->centavos($validated, 'processing_fee');
        $serviceFee = $this->centavos($validated, 'service_fee');
        $otherFee = $this->centavos($validated, 'other_fee_amount');

        $other = isset($validated['other_fee_detail']) ? trim((string) $validated['other_fee_detail']) : null;
        $purpose = isset($validated['purpose']) ? trim((string) $validated['purpose']) : null;

        $input = new LoanReconstructionInput(
            principalCentavos: $principal,
            balanceCentavos: $principalBalance,
            interestCentavos: $interest,
            interestBalanceCentavos: $interestBalance,
            interestRate: $rate,
            frequency: $frequency,
            interestMethod: $product->interest_method,
            dateReleased: $dateReleased,
            maturityDate: (string) $maturity,
            termInMonths: $termInMonths,
        );

        if ($maturityGiven && ($interestFromTerms ?? false)) {
            $this->refusePeriodMismatch($this->schedules->periodCount($input), $fromTerms['periods'], $frequency, $termInMonths);
        }

        if ($interestBalance > $interest) {
            throw ValidationException::withMessages(['interest_balance' => [sprintf(
                'The interest balance (%s) can\'t be more than the total interest (%s).',
                Money::format($interestBalance),
                Money::format($interest),
            )]]);
        }

        if ($principalBalance === 0 && $interestBalance === 0) {
            throw ValidationException::withMessages(['principal_balance' => [self::FULLY_PAID]]);
        }

        LoanNumberDuplicates::refuse($loanNo, $user);

        $plan = $this->writer->plan(new ImportedLoanFigures(
            loanNo: $loanNo,
            input: $input,
            purpose: $purpose === '' ? null : $purpose,
            deductions: ImportedLoanWriter::deductions(
                $processingFee,
                $serviceFee,
                $otherFee,
                $other === '' ? null : $other,
            ),
        ), $product);

        if (! $plan->schedule->isValid()) {
            throw ValidationException::withMessages($this->scheduleErrors($plan->schedule->errors));
        }

        if ($plan->deductionsExceedPrincipal()) {
            throw ValidationException::withMessages(['processing_fee' => [sprintf(
                'The fees deducted at release (%s) are more than the loan amount (%s). Check the Processing Fee, Service Fee and Other Fee.',
                Money::format($plan->totalDeductions()),
                Money::format($principal),
            )]]);
        }

        return [
            'plan' => $plan,
            'as_of_date' => (string) $validated['as_of_date'],
            'maturity_from_terms' => $maturityFromTerms ?? false,
            'interest_from_terms' => $interestFromTerms ?? false,
        ];
    }

    /**
     * The maturity date and the total interest the release engine gives these
     * terms: LoanService::buildAmortizationPreview() on an unsaved loan with a
     * months term, the product's interest method, and the rate in the period
     * the Data Import stores it in (CsvRatePeriod).
     *
     * `periods` is the engine's count in the reconstructor's units: rows for an
     * instalment loan, months for an upon-maturity one (which has one row).
     *
     * @return array{maturity_date: string, interest: int, periods: int}
     *
     * @throws ValidationException when the engine can't build these terms
     */
    private function fromTerms(LoanProduct $product, int $principal, string $rate, string $frequency, int $termInMonths, string $dateReleased): array
    {
        $refusal = ValidationException::withMessages(['payment_frequency' => [sprintf(
            'A %s loan paid %s can\'t be scheduled from these terms. Check the payment frequency and the term, or enter the maturity date and total interest.',
            mb_strtolower(self::METHOD_WORDS[$product->interest_method] ?? 'product\'s'),
            str_replace('_', ' ', $frequency),
        )]]);

        try {
            $stub = (new Loan)->forceFill([
                'principal_amount' => ImportedLoanWriter::pesos($principal),
                'interest_rate' => $rate,
                'interest_method' => $product->interest_method,
                'term' => $termInMonths,
                'term_unit' => TermUnit::Months->value,
                'interest_rate_frequency' => CsvRatePeriod::forPaymentFrequency($frequency),
                'frequency' => $frequency,
                'start_date' => $dateReleased,
                'maturity_date' => LoanTermSchedule::maturityDate(Carbon::parse($dateReleased), $termInMonths, TermUnit::Months->value, $frequency),
                'schedule_rounding' => Loan::SCHEDULE_ROUNDING_EXACT,
            ]);

            $rows = $this->loans->buildAmortizationPreview($stub);
        } catch (Throwable) {
            throw $refusal;
        }

        if ($rows === []) {
            throw $refusal;
        }

        $totals = $this->loans->withShareCapitalBuildUp($rows, 0)['totals'];

        return [
            'maturity_date' => (string) end($rows)['due_date'],
            'interest' => LoanService::toCentavos((float) $totals['interest_due']),
            'periods' => $frequency === 'upon_maturity' ? $termInMonths : count($rows),
        ];
    }

    /**
     * A typed maturity date with the total interest left blank: the interest
     * comes from the term, but the schedule's periods come from the dates. The
     * two must count the same periods, or the interest is spread over a
     * schedule it wasn't worked out for. `$fromDates` is the reconstructor's
     * own count (null when the dates give none; the schedule's own errors
     * answer that).
     *
     * @throws ValidationException
     */
    private function refusePeriodMismatch(?int $fromDates, int $fromTerm, string $frequency, int $termInMonths): void
    {
        if ($fromDates === null || $fromDates === $fromTerm) {
            return;
        }

        $fix = 'Correct the term or the maturity date, or type the Total Interest.';

        if ($frequency === 'upon_maturity') {
            $message = sprintf(
                'The maturity date gives a %d-month term, but the term is %s. %s',
                $fromDates,
                $this->months($termInMonths),
                $fix,
            );
        } else {
            $words = self::PAYMENT_WORDS[$frequency] ?? ['payment', 'payments'];
            $message = sprintf(
                'The maturity date gives %d %s, but a %d-month term gives %d. %s',
                $fromDates,
                $words[$fromDates === 1 ? 0 : 1],
                $termInMonths,
                $fromTerm,
                $fix,
            );
        }

        throw ValidationException::withMessages(['maturity_date' => [$message]]);
    }

    private function months(int $count): string
    {
        return $count === 1 ? '1 month' : "{$count} months";
    }

    /**
     * The reconstructor's refusals, on the form's fields and in its words.
     *
     * @param  list<RowNote>  $errors
     * @return array<string, list<string>>
     */
    private function scheduleErrors(array $errors): array
    {
        $byField = [];

        foreach ($errors as $note) {
            $field = self::FIELDS[$note->field] ?? 'principal_amount';
            $byField[$field][] = $this->inFormWords($note);
        }

        return $byField === []
            ? ['principal_amount' => ['The payment schedule for this loan could not be rebuilt from the figures given.']]
            : $byField;
    }

    /**
     * The rebuilt schedule's warnings and the product-bounds breach, in words.
     * The product-bounds breach answers on `loan_product_id`.
     *
     * @return list<array{field: string, message: string}>
     */
    private function warnings(ImportedLoanPlan $plan, bool $maturityFromTerms): array
    {
        // A maturity date the release engine chose is where these terms end,
        // a shorter last instalment included, so it is never "off schedule".
        $notes = array_values(array_filter(
            $plan->schedule->warnings,
            static fn (RowNote $note): bool => ! ($maturityFromTerms && $note->code === 'maturity_off_schedule'),
        ));

        $warnings = array_map(fn (RowNote $note): array => [
            'field' => self::FIELDS[$note->field] ?? 'principal_amount',
            'message' => $this->inFormWords($note),
        ], $notes);

        $breaches = $plan->breaches();

        if ($breaches !== []) {
            $warnings[] = [
                'field' => 'loan_product_id',
                'message' => sprintf(
                    'This loan is outside the limits set on %s: %s. It will be added exactly as entered, since it is an existing loan, but the same figures would be refused on a new loan application.',
                    $plan->product->name,
                    implode('; ', array_map(static fn (string $breach): string => self::BREACH_WORDS[$breach] ?? str_replace('_', ' ', $breach), $breaches)),
                ),
            ];
        }

        return $warnings;
    }

    /**
     * A reconstructor note as the form says it. Its notes are worded for a
     * file ("as the file says", "the row was not imported"); the form's own
     * words replace them for the notes this form can meet.
     */
    private function inFormWords(RowNote $note): string
    {
        return match ($note->code) {
            'maturity_off_schedule' => 'The maturity date does not fall exactly on a due date for this payment frequency. The last instalment is dated on the maturity date, and the periods before it fall on the usual due dates.',
            'term_disagrees_with_dates' => 'The term in months does not match the date released and the maturity date. The dates were used to build the schedule.',
            'principal_ladder_fallback' => 'The standard schedule for these terms does not add up to the loan amount, so the principal was spread evenly across the periods. The total is exact; the per-period split may differ from your records.',
            'allocation_residue' => 'The amounts already paid, worked out from these balances, can\'t be spread across the schedule without money left over, so the loan can\'t be added. Check the balances against the loan amount and the total interest.',
            'term_too_long' => 'This loan runs for more periods than Lendy can hold. Check the date released and the maturity date.',
            default => str_replace(
                ['The row was not imported.', 'The row was not imported', 'the file says', 'in the file'],
                ['The loan can\'t be added.', 'The loan can\'t be added', 'was entered', 'entered'],
                $note->message,
            ),
        };
    }

    /**
     * A money field in whole centavos; blank is null. A typed amount Money
     * can't read is refused on its own field, never read as ₱0.00. The
     * request's format rule refuses these first; this keeps a value that slips
     * past it from being saved as nothing.
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws ValidationException
     */
    private function centavos(array $validated, string $field): ?int
    {
        $value = $validated[$field] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        return Money::toCentavos(is_string($value) || is_int($value) || is_float($value) ? $value : null)
            ?? throw $this->unreadableAmount($field);
    }

    /**
     * A required money field in whole centavos.
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws ValidationException
     */
    private function requiredCentavos(array $validated, string $field): int
    {
        return $this->centavos($validated, $field) ?? throw $this->unreadableAmount($field);
    }

    private function unreadableAmount(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => [sprintf(
            ExistingLoanRequest::AMOUNT_IN_FIGURES,
            ExistingLoanRequest::MONEY_FIELDS[$field] ?? 'amount',
        )]]);
    }
}
