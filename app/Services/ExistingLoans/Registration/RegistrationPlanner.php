<?php

namespace App\Services\ExistingLoans\Registration;

use App\Enums\TermUnit;
use App\Models\Borrower;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\ExistingLoans\LoanNumberDuplicates;
use App\Services\AmortizationCalculatorService;
use App\Services\LoanRateRange;
use App\Services\LoanService;
use App\Services\Penalties\PenaltyTerms;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads a registration's saved steps into a RegistrationPlan, checking again
 * everything that may have changed since each step was saved: the member, the
 * product and its rate range, the engine's schedule, and how the steps fit
 * together. Writes nothing.
 *
 * The schedule is the release engine's (plan §3.1):
 * LoanService::buildAmortizationPreview() on an unsaved loan carrying the
 * original terms, the product's interest method, term unit, rate period and
 * penalty terms (as a new loan copies them), and `start_date` = the historical
 * release date, the code behind POST /loans/preview and every release.
 */
final class RegistrationPlanner
{
    /** The steps a plan needs saved; fees and payments default to none. */
    public const REQUIRED_STEPS = ['member', 'details'];

    public const MISSING_STEPS = 'Fill in the %s step first.';

    /** @var array<string, string> */
    public const STEP_WORDS = [
        'member' => 'Member',
        'details' => 'Original Details',
        'fees' => 'Fees',
        'schedule' => 'Schedule',
        'payments' => 'Past Payments',
        'reconciliation' => 'Reconciliation',
    ];

    public function __construct(private readonly LoanService $loans) {}

    /**
     * Every read of a draft (preview, reconciliation, adjustment, Confirm)
     * goes through here, so a Loan No. another loan took after step 2 was
     * saved is refused in words before anything is written.
     *
     * @throws ValidationException when a required step is missing or no longer holds
     */
    public function plan(ExistingLoanRegistration $registration, User $user): RegistrationPlan
    {
        foreach (self::REQUIRED_STEPS as $step) {
            if ($registration->stepPayload($step) === null) {
                throw ValidationException::withMessages(['step' => [sprintf(self::MISSING_STEPS, self::STEP_WORDS[$step])]]);
            }
        }

        $details = (array) $registration->stepPayload('details');
        $member = Borrower::query()->find((int) $registration->borrower_id, ['id', 'branch_id', 'status']);

        if ($member === null || $member->branch_id === null) {
            throw ValidationException::withMessages(['borrower_id' => ['Choose the member again: the member chosen is no longer on file or has no branch.']]);
        }

        LoanNumberDuplicates::refuse((string) $details['external_loan_no'], $user);

        $product = LoanProduct::query()->find((int) $details['loan_product_id']);

        if ($product === null) {
            throw ValidationException::withMessages(['loan_product_id' => ['The loan product chosen is no longer on file. Choose another.']]);
        }

        $stub = $this->stub($product, $details);
        $engineRows = $this->engineRows($stub, $details);
        $rows = $this->rows($registration, $engineRows);
        $adjusted = $registration->stepPayload('schedule') !== null && ($registration->stepPayload('schedule')['rows'] ?? null) !== null;

        $fees = $this->fees($registration);
        self::assertFeesWithinPrincipal(
            array_sum(array_map(static fn (array $fee): int => $fee['status'] === 'deducted' ? $fee['amount'] : 0, $fees)),
            (int) Money::toCentavos((string) $details['principal_amount']),
        );
        [$payments, $penalties] = $this->history($registration, $details, $rows);

        return new RegistrationPlan(
            product: $product,
            borrowerId: (int) $member->id,
            branchId: (int) $member->branch_id,
            details: $details + ['principal_centavos' => Money::toCentavos((string) $details['principal_amount'])],
            stub: $stub,
            engineRows: $engineRows,
            rows: $rows,
            adjusted: $adjusted,
            fees: $fees,
            payments: $payments,
            penalties: $penalties,
            asOf: (string) $details['as_of_date'],
            scbCentavos: Money::toCentavos((string) ($details['scb_amount'] ?? '0')) ?? 0,
        );
    }

    /**
     * The unsaved loan the engine schedules: the original terms and what a new
     * loan copies from its product (LoanService::productSnapshot()). The rate
     * is held to the product's range in the product's own rate period
     * (LoanRateRange), compared exactly.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws ValidationException
     */
    public function stub(LoanProduct $product, array $details): Loan
    {
        $stub = (new Loan)->forceFill([
            'loan_product_id' => $product->id,
            'interest_method' => $product->interest_method,
            'term_unit' => $product->term_unit->value,
            'interest_rate_frequency' => $product->interest_rate_frequency->value,
            ...PenaltyTerms::forProduct($product),
            'grace_period_days' => $product->grace_period_days,
            'principal_amount' => (string) $details['principal_amount'],
            'interest_rate' => (string) $details['interest_rate'],
            'term' => (int) $details['term'],
            'frequency' => (string) $details['frequency'],
            'start_date' => (string) $details['date_released'],
            'scb_amount' => (string) ($details['scb_amount'] ?? '0.00'),
            'schedule_rounding' => Loan::SCHEDULE_ROUNDING_EXACT,
        ]);

        LoanRateRange::assertChangeable($stub, $product, (string) $details['interest_rate']);

        return $stub;
    }

    /**
     * The release engine's schedule for these terms.
     *
     * @param  array<string, mixed>  $details
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException when the engine can't schedule them
     */
    public function engineRows(Loan $stub, array $details): array
    {
        $refusal = ValidationException::withMessages(['frequency' => [
            'These terms can\'t be scheduled: check the term and the payment frequency against the loan product.',
        ]]);

        try {
            $unit = $stub->term_unit instanceof TermUnit ? $stub->term_unit->value : (string) $stub->term_unit;
            $stub->maturity_date = $this->loans->maturityDateFor((string) $details['date_released'], (int) $details['term'], $unit, (string) $details['frequency']);
            $rows = $this->loans->buildAmortizationPreview($stub);
        } catch (ValidationException $refused) {
            throw $refused;
        } catch (Throwable) {
            throw $refusal;
        }

        if ($rows === []) {
            throw $refusal;
        }

        if (count($rows) > AmortizationCalculatorService::MAX_PERIODS) {
            throw ValidationException::withMessages(['term' => [sprintf(
                'These terms make %s instalments; a loan can have at most %s.',
                number_format(count($rows)),
                number_format(AmortizationCalculatorService::MAX_PERIODS),
            )]]);
        }

        return array_values($rows);
    }

    /**
     * The schedule the loan is registered with, in centavos: step 4's
     * adjusted rows when saved, else the engine's.
     *
     * @param  list<array<string, mixed>>  $engineRows
     * @return list<array{period_number: int, due_date: string, principal_due: int, interest_due: int}>
     *
     * @throws ValidationException when the saved rows no longer fit the engine's periods
     */
    private function rows(ExistingLoanRegistration $registration, array $engineRows): array
    {
        $saved = $registration->stepPayload('schedule')['rows'] ?? null;

        if (is_array($saved)) {
            if (count($saved) !== count($engineRows)) {
                throw ValidationException::withMessages(['rows' => ['The adjusted schedule no longer has the periods these terms make. Open the Schedule step and save it again.']]);
            }

            return array_map(static fn (array $row): array => [
                'period_number' => (int) $row['period_number'],
                'due_date' => (string) $row['due_date'],
                'principal_due' => (int) Money::toCentavos((string) $row['principal_due']),
                'interest_due' => (int) Money::toCentavos((string) $row['interest_due']),
            ], array_values($saved));
        }

        return array_map(static fn (array $row): array => [
            'period_number' => (int) $row['period_number'],
            'due_date' => (string) $row['due_date'],
            'principal_due' => LoanService::toCentavos((float) $row['principal_due']),
            'interest_due' => LoanService::toCentavos((float) $row['interest_due']),
        ], $engineRows);
    }

    /**
     * Step 3's items, in centavos.
     *
     * @return list<array{name: string, type: string, amount: int, status: string}>
     */
    private function fees(ExistingLoanRegistration $registration): array
    {
        return array_map(static fn (array $item): array => [
            'name' => (string) $item['name'],
            'type' => (string) $item['type'],
            'amount' => (int) Money::toCentavos((string) $item['amount']),
            'status' => (string) $item['status'],
        ], array_values($registration->stepPayload('fees')['items'] ?? []));
    }

    /**
     * Step 5's payments in date order (then as entered) and penalties, held
     * again to the release date, the as-of date and the schedule's periods,
     * which a later change to step 2 or 4 may have moved.
     *
     * @param  array<string, mixed>  $details
     * @param  list<array{period_number: int, due_date: string, principal_due: int, interest_due: int}>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function history(ExistingLoanRegistration $registration, array $details, array $rows): array
    {
        $saved = $registration->stepPayload('payments') ?? [];
        $errors = [];
        $payments = [];

        foreach (array_values($saved['payments'] ?? []) as $i => $payment) {
            $message = PaymentRules::dateRefusal((string) $payment['payment_date'], $details);

            if ($message !== null) {
                $errors["payments.{$i}.payment_date"] = [$message];
            }

            $payments[] = [
                'index' => $i,
                'sequence' => $i + 1,
                'payment_date' => (string) $payment['payment_date'],
                'amount' => (int) Money::toCentavos((string) $payment['amount']),
                'method' => (string) $payment['method'],
                'reference_number' => $payment['reference_number'] ?? null,
                'remarks' => $payment['remarks'] ?? null,
            ];
        }

        $penalties = [];
        $dueDates = array_column($rows, 'due_date', 'period_number');

        foreach (array_values($saved['penalties'] ?? []) as $i => $penalty) {
            $message = PaymentRules::penaltyRefusal((int) $penalty['period_number'], (string) $penalty['charged_on'], $dueDates, $details);

            if ($message !== null) {
                $errors[$message[0] === 'period' ? "penalties.{$i}.period_number" : "penalties.{$i}.charged_on"] = [$message[1]];
            }

            $penalties[] = [
                'period_number' => (int) $penalty['period_number'],
                'charged_on' => (string) $penalty['charged_on'],
                'amount' => (int) Money::toCentavos((string) $penalty['amount']),
                'remarks' => $penalty['remarks'] ?? null,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        usort($payments, static fn (array $a, array $b): int => [$a['payment_date'], $a['index']] <=> [$b['payment_date'], $b['index']]);

        // `sequence` is the chronological order the replay records them in;
        // `index` is where each was entered, for its errors.
        foreach ($payments as $k => $payment) {
            $payments[$k]['sequence'] = $k + 1;
        }

        return [$payments, $penalties];
    }

    /**
     * Fees deducted from the proceeds can't exceed the loan amount: checked
     * on step 3 and again on every plan, so lowering the principal later can
     * never store negative net proceeds.
     *
     * @throws ValidationException
     */
    public static function assertFeesWithinPrincipal(int $deducted, int $principal): void
    {
        if ($deducted > $principal) {
            throw ValidationException::withMessages(['items' => [sprintf(
                'The fees deducted from proceeds (%s) are more than the original loan amount (%s).',
                Money::format($deducted),
                Money::format($principal),
            )]]);
        }
    }

    /** "Jan 15, 2026". */
    public static function day(string $date): string
    {
        return Carbon::parse($date)->format('M j, Y');
    }
}
