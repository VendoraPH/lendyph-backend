<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\Borrower;
use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\Billing\BillableEvents;
use App\Services\CsvImport\ImportedLoanWriter;
use App\Services\LoanService;
use App\Services\RepaymentService;
use Illuminate\Validation\ValidationException;

/**
 * The wizard's answers (plan §5): a draft as saved, a list row, and the
 * replay's preview. Every figure is the server's, as a two-decimal string;
 * every status and type also comes in words. A member reads by id, name and
 * code only (the round fz minimum).
 */
final class RegistrationPresenter
{
    /** @var array<string, string> */
    private const LOAN_STATUS_WORDS = [
        'released' => 'Current',
        'ongoing' => 'Current',
        'past_due' => 'Past Due',
        'completed' => 'Completed',
        'defaulted' => 'Defaulted',
        'restructured' => 'Restructured',
        'void' => 'Voided',
    ];

    /** @var array<string, string> */
    private const PERIOD_STATUS_WORDS = [
        'pending' => 'Pending',
        'partial' => 'Partly Paid',
        'overdue' => 'Overdue',
        'paid' => 'Paid',
        'closed' => 'Closed',
    ];

    /** A draft's Loan No. on the registrations list: its number is given when it is saved. */
    public const ASSIGNED_ON_SAVE = 'Assigned on save';

    public function __construct(
        private readonly OpeningPosition $openingPosition,
        private readonly BillableEvents $billing,
        private readonly RepaymentService $repayments,
        private readonly RegistrationPlanner $planner,
        private readonly RegistrationCatalogFees $catalog,
    ) {}

    /** @return array<string, mixed> */
    public function draft(ExistingLoanRegistration $registration): array
    {
        $payload = $registration->payload ?? [];
        $loan = $registration->loan_id === null ? null : Loan::query()->find($registration->loan_id, ['id', ...Loan::DISPLAY_NUMBER_COLUMNS]);

        return [
            'id' => $registration->id,
            'status' => $registration->status,
            'status_label' => ExistingLoanRegistration::STATUS_WORDS[$registration->status] ?? $registration->status,
            'member' => $this->member($registration->borrower_id),
            'branch_id' => $registration->branch_id,
            'account_officer' => $this->officer($payload['details']['account_officer_id'] ?? null),
            'co_makers' => $this->coMakers($payload['details']['co_maker_ids'] ?? []),
            'catalog_fees' => $registration->isDraft() ? $this->catalogFees($payload['details'] ?? null) : [],
            'steps' => array_intersect_key($payload, array_flip(ExistingLoanRegistration::STEPS)),
            'completed_steps' => array_values(array_filter(
                ExistingLoanRegistration::STEPS,
                static fn (string $step): bool => $step === 'reconciliation'
                    ? $registration->confirmed_figures !== null
                    : array_key_exists($step, $payload),
            )),
            'confirmed' => $registration->confirmed_figures !== null,
            'confirmed_figures' => $registration->confirmed_figures,
            'recorded_figures' => $registration->recorded_figures,
            'adjustments' => $registration->adjustments()->orderBy('id')->get()
                ->map(fn (ExistingLoanAdjustment $a): array => $this->adjustment($a))->all(),
            'registration_fee' => ImportedLoanWriter::pesos($this->billing->registrationFeeCentavos()),
            'opening_balances' => [
                'answer_required' => $this->openingPosition->answerRequired($payload['details']['date_released'] ?? null),
                'as_of' => $this->openingPosition->finalisedAsOf(),
            ],
            'in_opening_balances' => $registration->in_opening_balances,
            'loan' => $loan === null ? null : ['id' => $loan->id, 'display_number' => $loan->displayNumber()],
            'registered_at' => $registration->registered_at?->toIso8601String(),
            'created_at' => $registration->created_at?->toIso8601String(),
            'updated_at' => $registration->updated_at?->toIso8601String(),
        ];
    }

    /**
     * One list row. A registered row reads its loan's figures now, from the
     * loan summary, so it agrees with the loan page. A voided row owes nothing
     * in Lendy, so its `total_outstanding` is null.
     *
     * @return array<string, mixed>
     */
    public function row(ExistingLoanRegistration $registration, ?Loan $loan): array
    {
        $details = $registration->payload['details'] ?? [];
        // A voided registration owes nothing in Lendy: no outstanding.
        $owes = $loan !== null && $registration->status !== ExistingLoanRegistration::STATUS_VOIDED && $loan->status !== 'void';
        $summary = $owes ? $this->repayments->getLoanSummary($loan) : null;
        $displayStatus = $loan?->displayStatus();

        return [
            'id' => $registration->id,
            'status' => $registration->status,
            'status_label' => ExistingLoanRegistration::STATUS_WORDS[$registration->status] ?? $registration->status,
            // A registered loan's EXST- number; a draft gets one only when it
            // is saved (CRM task LLMP-1, review L4).
            'loan_number' => $loan?->displayNumber() ?? ($registration->isDraft() ? self::ASSIGNED_ON_SAVE : null),
            // The previous loan no. from the coop's records, when one was given
            // (D5).
            'previous_loan_no' => $loan === null ? ($details['external_loan_no'] ?? null) : $loan->external_loan_no,
            'member' => $this->member($registration->borrower_id),
            'original_release_date' => $details['date_released'] ?? null,
            'original_loan_amount' => $details['principal_amount'] ?? null,
            'as_of_date' => $details['as_of_date'] ?? null,
            'total_outstanding' => $summary === null ? null : self::money($summary['total_outstanding']),
            'loan' => $loan === null ? null : ['id' => $loan->id, 'display_number' => $loan->displayNumber()],
            'display_status' => $displayStatus,
            'display_status_label' => $displayStatus === null ? null : (self::LOAN_STATUS_WORDS[$displayStatus] ?? $displayStatus),
            'registered_at' => $registration->registered_at?->toIso8601String(),
            'updated_at' => $registration->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The replay's preview: both schedules, each past payment's allocation,
     * each period as the replay leaves it, the opening figures and the
     * reconciliation.
     *
     * @param  array<string, mixed>  $replay
     * @return array<string, mixed>
     */
    public function preview(ExistingLoanRegistration $registration, RegistrationPlan $plan, array $replay): array
    {
        $original = array_map(static fn (array $row): array => [
            'period_number' => (int) $row['period_number'],
            'due_date' => (string) $row['due_date'],
            'principal_due' => self::money($row['principal_due']),
            'interest_due' => self::money($row['interest_due']),
            'total_due' => ImportedLoanWriter::pesos(LoanService::toCentavos((float) $row['principal_due']) + LoanService::toCentavos((float) $row['interest_due'])),
        ], $plan->engineRows);

        $rows = array_map(static fn (array $row): array => [
            'period_number' => $row['period_number'],
            'due_date' => $row['due_date'],
            'principal_due' => ImportedLoanWriter::pesos($row['principal_due']),
            'interest_due' => ImportedLoanWriter::pesos($row['interest_due']),
            'total_due' => ImportedLoanWriter::pesos($row['principal_due'] + $row['interest_due']),
        ], $plan->rows);

        $payments = $replay['payments'];
        usort($payments, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        $figures = $replay['figures'];
        $confirmed = $registration->confirmed_figures;
        $recorded = $registration->recorded_figures ?? [];

        return [
            'schedule' => [
                'original' => $original,
                'adjusted' => $plan->adjusted ? $rows : null,
                'totals' => [
                    'principal_due' => ImportedLoanWriter::pesos(array_sum(array_column($plan->rows, 'principal_due'))),
                    'interest_due' => ImportedLoanWriter::pesos(array_sum(array_column($plan->rows, 'interest_due'))),
                    'total_due' => ImportedLoanWriter::pesos(array_sum(array_column($plan->rows, 'principal_due')) + array_sum(array_column($plan->rows, 'interest_due'))),
                ],
            ],
            'fees' => [
                'items' => array_map(static fn (array $fee): array => [
                    'fee_id' => $fee['fee_id'] ?? null,
                    'name' => $fee['name'],
                    'type' => $fee['type'],
                    'type_label' => RegistrationSteps::FEE_TYPE_WORDS[$fee['type']] ?? $fee['type'],
                    'amount' => ImportedLoanWriter::pesos($fee['amount']),
                    'status' => $fee['status'],
                    'status_label' => RegistrationSteps::FEE_STATUS_WORDS[$fee['status']] ?? $fee['status'],
                ], $plan->fees),
                'total_deductions' => ImportedLoanWriter::pesos($plan->deductedCentavos()),
                'net_proceeds' => ImportedLoanWriter::pesos($plan->principalCentavos() - $plan->deductedCentavos()),
            ],
            'payments' => array_map(static fn (array $payment): array => [
                ...array_diff_key($payment, ['index' => true]),
                'method_label' => PaymentRules::METHOD_WORDS[$payment['method']] ?? $payment['method'],
            ], $payments),
            'periods' => array_map(static fn (array $period): array => [
                'period_number' => (int) $period['period_number'],
                'due_date' => (string) $period['due_date'],
                'principal_due' => self::money($period['principal_due']),
                'interest_due' => self::money($period['interest_due']),
                'penalty_due' => self::money($period['penalty_amount']),
                'principal_paid' => self::money($period['principal_paid']),
                'interest_paid' => self::money($period['interest_paid']),
                'penalty_paid' => self::money($period['penalty_paid']),
                'remaining_balance' => self::money($period['remaining_balance']),
                'status' => (string) $period['status'],
                'status_label' => self::PERIOD_STATUS_WORDS[(string) $period['status']] ?? (string) $period['status'],
            ], $replay['periods']),
            'figures' => $figures,
            'computed_before_adjustments' => $replay['before'],
            'reconciliation' => [
                'confirmed' => $confirmed !== null && self::same($figures, $confirmed) && RegistrationRegistrar::sameDeductions($plan, $confirmed),
                'components' => array_map(static function (string $component) use ($figures, $recorded): array {
                    $computed = RegistrationRegistrar::signedCentavos((string) $figures[RegistrationReplay::COMPONENT_FIGURES[$component]]);
                    $record = isset($recorded[$component]) ? RegistrationRegistrar::signedCentavos((string) $recorded[$component]) : null;

                    return [
                        'component' => $component,
                        'label' => ExistingLoanAdjustment::COMPONENT_WORDS[$component],
                        'computed' => ImportedLoanWriter::pesos($computed),
                        'recorded' => $record === null ? null : ImportedLoanWriter::pesos($record),
                        'difference' => $record === null ? null : self::signed($record - $computed),
                    ];
                }, array_keys(RegistrationReplay::COMPONENT_FIGURES)),
                'adjustments' => $registration->adjustments()->orderBy('id')->get()
                    ->map(fn (ExistingLoanAdjustment $a): array => $this->adjustment($a))->all(),
            ],
            'registration_fee' => ImportedLoanWriter::pesos($this->billing->registrationFeeCentavos()),
            'opening_balances' => [
                'answer_required' => $this->openingPosition->answerRequired($plan->releaseDate()),
                'as_of' => $this->openingPosition->finalisedAsOf(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function adjustment(ExistingLoanAdjustment $adjustment): array
    {
        return [
            'id' => $adjustment->id,
            'component' => $adjustment->component,
            'label' => ExistingLoanAdjustment::COMPONENT_WORDS[$adjustment->component] ?? $adjustment->component,
            'computed' => self::money($adjustment->computed),
            'recorded' => self::money($adjustment->recorded),
            'difference' => self::money($adjustment->difference),
            'reason' => $adjustment->reason,
            'document_id' => $adjustment->document_id,
            'approved_by' => $adjustment->approved_by,
            'created_at' => $adjustment->created_at?->toIso8601String(),
        ];
    }

    /**
     * The account officer by name only, as the AO staff list answers
     * (StaffResource): nothing else about the user.
     *
     * @return array{id: int, name: string}|null
     */
    private function officer(mixed $officerId): ?array
    {
        if ($officerId === null) {
            return null;
        }

        $officer = User::query()->find((int) $officerId, ['id', 'first_name', 'last_name']);

        return $officer === null ? null : ['id' => $officer->id, 'name' => $officer->full_name];
    }

    /**
     * The Settings → Fees rules step 3 can pick for the saved terms, each
     * with the server's amount; none until step 2 is saved, or while its
     * terms no longer hold (the preview names why).
     *
     * @param  array<string, mixed>|null  $details
     * @return list<array<string, mixed>>
     */
    private function catalogFees(?array $details): array
    {
        if ($details === null) {
            return [];
        }

        $product = LoanProduct::query()->find((int) $details['loan_product_id']);

        if ($product === null) {
            return [];
        }

        try {
            $stub = $this->planner->stub($product, $details);
            $this->planner->engineRows($stub, $details);
            $applicable = $this->catalog->applicable($stub);
        } catch (ValidationException) {
            return [];
        }

        return array_values(array_map(static fn (array $fee): array => [
            'fee_id' => $fee['fee_id'],
            'name' => $fee['name'],
            'type' => $fee['type'],
            'type_label' => RegistrationSteps::FEE_TYPE_WORDS[$fee['type']] ?? $fee['type'],
            'amount' => ImportedLoanWriter::pesos($fee['amount']),
            'calculation' => $fee['calculation'],
            'calculation_label' => $fee['calculation_label'],
        ], $applicable));
    }

    /**
     * Step 2's co-makers, in the order `co_maker_ids` lists them, by id, name
     * and member code only (the round fz minimum), in one read, so the screen
     * reads no member per co-maker. A member no longer on file is left out.
     *
     * @return list<array{id: int, name: string, member_code: ?string}>
     */
    private function coMakers(mixed $ids): array
    {
        $ids = RegistrationSecurity::ids($ids);

        if ($ids === []) {
            return [];
        }

        $members = Borrower::query()->whereKey($ids)
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code'])
            ->keyBy('id');

        return array_values(array_filter(array_map(
            static fn (int $id): ?array => $members->has($id)
                ? ['id' => $id, 'name' => $members[$id]->full_name, 'member_code' => $members[$id]->borrower_code]
                : null,
            $ids,
        )));
    }

    /** @return array{id: int, name: string, borrower_code: ?string}|null */
    private function member(?int $borrowerId): ?array
    {
        if ($borrowerId === null) {
            return null;
        }

        $member = Borrower::query()->find($borrowerId, ['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code']);

        return $member === null ? null : ['id' => $member->id, 'name' => $member->full_name, 'borrower_code' => $member->borrower_code];
    }

    private static function money(mixed $pesos): string
    {
        return self::signed(LoanService::toCentavos((float) $pesos));
    }

    private static function signed(int $centavos): string
    {
        return ($centavos < 0 ? '-' : '').ImportedLoanWriter::pesos(abs($centavos));
    }

    /**
     * @param  array<string, string|null>  $a
     * @param  array<string, mixed>  $b
     */
    private static function same(array $a, array $b): bool
    {
        foreach (RegistrationReplay::CONFIRMED_KEYS as $key) {
            if (($a[$key] ?? null) !== ($b[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
