<?php

namespace App\Services\ExistingLoans\Registration;

use App\Enums\LoanFrequency;
use App\Http\Requests\Concerns\DateInputMessages;
use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Models\User;
use App\Rules\MemberBranchTakesNew;
use App\Rules\MemberHasBranch;
use App\Rules\NotAFormerMember;
use App\Services\Branches\BranchWriteGuard;
use App\Services\ExistingLoans\PossibleDuplicateLoan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Each wizard step's field rules and their words (plan §5): what
 * `PUT /existing-loans/registrations/{id}/steps/{step}` checks before
 * RegistrationRegistrar checks how the step fits the others. Dates are
 * `Y-m-d` only; money is pesos with at most two decimals.
 */
final class RegistrationSteps
{
    /** The fee types step 3 records (the release's classification vocabulary). */
    public const FEE_TYPES = ['processing_fee', 'service_fee', 'notarial_fee', 'insurance_premium', 'share_capital', 'tax', 'other'];

    /** @var array<string, string> */
    public const FEE_TYPE_WORDS = [
        'processing_fee' => 'Processing Fee',
        'service_fee' => 'Service Fee',
        'notarial_fee' => 'Notarial Fee',
        'insurance_premium' => 'Insurance Premium',
        'share_capital' => 'Share Capital',
        'tax' => 'Tax',
        'other' => 'Other Fee',
    ];

    public const FEE_STATUSES = ['deducted', 'paid_separately', 'unpaid'];

    /** @var array<string, string> */
    public const FEE_STATUS_WORDS = [
        'deducted' => 'Deducted from proceeds',
        'paid_separately' => 'Paid separately',
        'unpaid' => 'Unpaid',
    ];

    private const MAX_MONEY = '9999999999.99';

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the validated fields
     *
     * @throws ValidationException
     */
    public static function validate(string $step, array $input, User $user): array
    {
        return Validator::make($input, self::rules($step, $user), self::messages($step))->validate();
    }

    /** @return array<string, mixed> */
    private static function rules(string $step, User $user): array
    {
        $money = ['numeric', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/', 'max:'.self::MAX_MONEY];
        $date = ['date', 'date_format:Y-m-d'];

        return match ($step) {
            'member' => [
                'borrower_id' => [
                    'bail', 'required', 'integer',
                    new NotAFormerMember,
                    ExistingLoanRequest::activeMemberRule(),
                    new MemberHasBranch,
                    new MemberBranchTakesNew(BranchWriteGuard::LOANS, $user),
                ],
            ],
            'details' => [
                // The previous loan no., optional (CRM task LLMP-1, D5): the
                // loan's own number is its EXST- number, given at Confirm & Save.
                'external_loan_no' => ['nullable', 'string', 'max:50'],
                // "Save anyway" beside a likely duplicate (PossibleDuplicateLoan).
                PossibleDuplicateLoan::CONFIRM_FIELD => ['sometimes', 'boolean'],
                'loan_product_id' => ['bail', 'required', 'integer', Rule::exists('loan_products', 'id')],
                'principal_amount' => ['required', ...$money, 'gt:0'],
                'interest_rate' => ['required', 'numeric', 'decimal:0,4', 'regex:/^\d+(\.\d{1,4})?$/', 'min:0', 'max:100'],
                'term' => ['required', 'integer', 'min:1', 'max:3650'],
                'frequency' => ['required', LoanFrequency::rule()],
                'date_released' => ['required', ...$date, 'before_or_equal:today'],
                'as_of_date' => ['required', ...$date, 'after_or_equal:date_released', 'before_or_equal:today'],
                'purpose' => ['nullable', 'string', 'max:500'],
                // Active staff holding loans:create in the member's branch:
                // RegistrationSecurity, which names no one when it refuses.
                'account_officer_id' => ['nullable', 'integer'],
                'scb_amount' => ['nullable', ...$money, 'min:0'],
                'first_payment_date' => ['nullable', ...$date],
                'co_maker_ids' => ['nullable', 'array', 'max:10'],
                'co_maker_ids.*' => ['bail', 'integer', 'min:1', 'distinct'],
                'collateral_ids' => ['nullable', 'array', 'max:20'],
                'collateral_ids.*' => ['bail', 'integer', 'min:1', 'distinct'],
            ],
            'fees' => [
                'items' => ['present', 'array', 'max:20'],
                // A catalog fee (Settings → Fees) by its id, worked out by the
                // server (RegistrationCatalogFees), or a typed historical item.
                'items.*.fee_id' => ['nullable', 'integer', 'min:1', 'distinct'],
                'items.*.name' => ['required_without:items.*.fee_id', 'nullable', 'string', 'max:100'],
                'items.*.type' => ['required_without:items.*.fee_id', 'nullable', Rule::in(self::FEE_TYPES)],
                'items.*.amount' => ['required_without:items.*.fee_id', 'nullable', ...$money, 'gt:0'],
                'items.*.status' => ['required', Rule::in(self::FEE_STATUSES)],
            ],
            'schedule' => [
                'rows' => ['present', 'nullable', 'array'],
                'rows.*.period_number' => ['required', 'integer', 'min:1'],
                'rows.*.due_date' => ['required', ...$date],
                'rows.*.principal_due' => ['required', ...$money, 'min:0'],
                'rows.*.interest_due' => ['required', ...$money, 'min:0'],
            ],
            'payments' => [
                'payments' => ['present', 'array', 'max:1000'],
                'payments.*.payment_date' => ['required', ...$date],
                'payments.*.amount' => ['required', ...$money, 'gt:0'],
                'payments.*.method' => ['required', Rule::in(PaymentRules::METHODS)],
                'payments.*.reference_number' => ['nullable', 'string', 'max:100'],
                'payments.*.remarks' => ['nullable', 'string', 'max:500'],
                'penalties' => ['present', 'array', 'max:1000'],
                'penalties.*.period_number' => ['required', 'integer', 'min:1'],
                'penalties.*.charged_on' => ['required', ...$date],
                'penalties.*.amount' => ['required', ...$money, 'gt:0'],
                'penalties.*.remarks' => ['nullable', 'string', 'max:500'],
            ],
            'reconciliation' => [
                'recorded' => ['required', 'array'],
                'recorded.principal' => ['required', ...$money, 'min:0'],
                'recorded.interest' => ['required', ...$money, 'min:0'],
                'recorded.penalty' => ['required', ...$money, 'min:0'],
                'recorded.insurance' => ['required', ...$money, 'min:0'],
            ],
            default => [],
        };
    }

    /** @return array<string, string> */
    private static function messages(string $step): array
    {
        $amount = fn (string $field, string $words): array => [
            "{$field}.required" => "Enter the {$words}.",
            "{$field}.numeric" => "Enter the {$words} as an amount in pesos, such as 1500.00.",
            "{$field}.decimal" => "The {$words} can have at most two decimals (centavos).",
            "{$field}.regex" => "Enter the {$words} in figures, like 12500 or 12500.50.",
            "{$field}.max" => "The {$words} can be at most ₱9,999,999,999.99.",
            "{$field}.min" => "The {$words} can't be below ₱0.00.",
            "{$field}.gt" => "The {$words} must be more than ₱0.00.",
        ];

        return match ($step) {
            'member' => [
                'borrower_id.required' => 'Choose the member the loan belongs to.',
                'borrower_id.integer' => 'Choose the member the loan belongs to.',
            ],
            'details' => [
                ...DateInputMessages::calendar([
                    'date_released' => 'original release date',
                    'as_of_date' => 'balances-as-of date',
                    'first_payment_date' => 'first payment date',
                ]),
                ...$amount('principal_amount', 'original loan amount'),
                ...$amount('scb_amount', 'share capital build-up'),
                'external_loan_no.string' => 'Enter the previous loan no. from your records as text, or leave it blank.',
                'external_loan_no.max' => 'The previous loan no. can be at most 50 characters. A loan number is never cut short, since it tells one loan from another.',
                PossibleDuplicateLoan::CONFIRM_FIELD.'.boolean' => 'Say yes or no to saving beside the possible duplicate.',
                'loan_product_id.required' => 'Choose the loan product.',
                'loan_product_id.integer' => 'Choose the loan product.',
                'loan_product_id.exists' => 'Choose one of the loan products on file.',
                'interest_rate.required' => 'Enter the interest rate.',
                'interest_rate.numeric' => 'Enter the interest rate as a number, such as 3 or 2.5.',
                'interest_rate.decimal' => 'The interest rate can have at most four decimals.',
                'interest_rate.regex' => 'Enter the interest rate in figures, like 3 or 2.5.',
                'interest_rate.min' => 'The interest rate can\'t be below 0%.',
                'interest_rate.max' => 'The interest rate can be at most 100%.',
                'term.required' => 'Enter the term.',
                'term.integer' => 'Enter the term as a whole number.',
                'term.min' => 'The term must be at least 1.',
                'term.max' => 'The term can be at most 3,650.',
                'frequency.required' => 'Choose the payment frequency.',
                'frequency.in' => 'Choose daily, weekly, every 2 weeks, twice a month, monthly or upon maturity.',
                'date_released.required' => 'Enter the date the loan was originally released.',
                'date_released.before_or_equal' => 'The original release date can\'t be in the future.',
                'as_of_date.required' => 'Enter the date your record\'s balances are as of.',
                'as_of_date.after_or_equal' => 'The balances-as-of date can\'t be before the original release date.',
                'as_of_date.before_or_equal' => 'The balances-as-of date can\'t be after today.',
                'purpose.max' => 'The purpose can be at most 500 characters.',
                'account_officer_id.integer' => RegistrationSecurity::OFFICER_REFUSAL,
                'co_maker_ids.array' => 'Send the co-makers as a list of members.',
                'co_maker_ids.max' => 'A loan can have at most 10 co-makers.',
                'co_maker_ids.*.integer' => 'Choose each co-maker from the members on file.',
                'co_maker_ids.*.min' => 'Choose each co-maker from the members on file.',
                'co_maker_ids.*.distinct' => 'Each co-maker can be listed only once.',
                'collateral_ids.array' => 'Send the collateral as a list.',
                'collateral_ids.max' => 'A loan can have at most 20 collaterals.',
                'collateral_ids.*.integer' => 'Choose each collateral from the member\'s collateral register.',
                'collateral_ids.*.min' => 'Choose each collateral from the member\'s collateral register.',
                'collateral_ids.*.distinct' => 'Each collateral can be listed only once.',
            ],
            'fees' => [
                ...$amount('items.*.amount', 'fee amount'),
                'items.present' => 'Send the fees, or an empty list when there were none.',
                'items.array' => 'Send the fees as a list.',
                'items.max' => 'A loan can have at most 20 fees.',
                'items.*.fee_id.integer' => 'Choose the fee from Settings → Fees.',
                'items.*.fee_id.min' => 'Choose the fee from Settings → Fees.',
                'items.*.fee_id.distinct' => 'Each fee from Settings → Fees can be picked only once.',
                'items.*.name.required_without' => 'Enter the fee\'s name, or choose a fee from Settings → Fees.',
                'items.*.type.required_without' => 'Choose the fee\'s type.',
                'items.*.amount.required_without' => 'Enter the fee amount.',
                'items.*.name.max' => 'A fee\'s name can be at most 100 characters.',
                'items.*.type.required' => 'Choose the fee\'s type.',
                'items.*.type.in' => 'Choose processing fee, service fee, notarial fee, insurance premium, share capital, tax or other.',
                'items.*.status.required' => 'Say how the fee was settled.',
                'items.*.status.in' => 'Choose deducted from proceeds, paid separately or unpaid.',
            ],
            'schedule' => [
                ...DateInputMessages::calendar(['rows.*.due_date' => 'due date']),
                ...$amount('rows.*.principal_due', 'principal due'),
                ...$amount('rows.*.interest_due', 'interest due'),
                'rows.present' => 'Send the schedule\'s rows, or none to use the schedule these terms make.',
                'rows.array' => 'Send the schedule\'s rows as a list.',
            ],
            'payments' => [
                ...DateInputMessages::calendar([
                    'payments.*.payment_date' => 'payment date',
                    'penalties.*.charged_on' => 'penalty date',
                ]),
                ...$amount('payments.*.amount', 'payment amount'),
                ...$amount('penalties.*.amount', 'penalty amount'),
                'payments.present' => 'Send the past payments, or an empty list when there were none.',
                'payments.max' => 'A loan can have at most 1,000 past payments.',
                'penalties.present' => 'Send the past penalties, or an empty list when there were none.',
                'penalties.max' => 'A loan can have at most 1,000 past penalties.',
                'payments.*.method.required' => 'Choose how the payment was made.',
                'payments.*.method.in' => 'Choose cash, GCash, Maya, bank transfer or online.',
                'payments.*.reference_number.max' => 'A reference can be at most 100 characters.',
                'payments.*.remarks.max' => 'Remarks can be at most 500 characters.',
                'penalties.*.period_number.required' => 'Choose the period the penalty was charged on.',
                'penalties.*.period_number.integer' => 'Choose the period the penalty was charged on.',
                'penalties.*.period_number.min' => 'Choose the period the penalty was charged on.',
                'penalties.*.remarks.max' => 'Remarks can be at most 500 characters.',
            ],
            'reconciliation' => [
                ...$amount('recorded.principal', 'principal balance from your record'),
                ...$amount('recorded.interest', 'unpaid interest from your record'),
                ...$amount('recorded.penalty', 'unpaid penalty from your record'),
                ...$amount('recorded.insurance', 'insurance premium owed from your record'),
                'recorded.required' => 'Enter the balances your record shows.',
            ],
            default => [],
        };
    }
}
