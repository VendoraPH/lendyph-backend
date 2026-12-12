<?php

namespace App\Http\Requests\Loan;

use App\Enums\LoanFrequency;
use App\Http\Requests\Concerns\DateInputMessages;
use App\Models\Borrower;
use App\Rules\MemberBranchTakesNew;
use App\Rules\MemberHasBranch;
use App\Rules\NotAFormerMember;
use App\Services\Accounting\Money;
use App\Services\Branches\BranchWriteGuard;
use App\Services\CsvImport\LoanRowNormalizer;
use App\Services\ExistingLoans\PossibleDuplicateLoan;
use App\Support\WholeNumberId;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /existing-loans/preview` and `POST /existing-loans`: one existing loan
 * typed in from the coop's own records (the Add Existing Loan quick entry).
 *
 * Who: `imports:process` (Data Import) and `loans:create`. A member the caller
 * can't see answers 404, as member lookups do. The rules across fields that
 * need the product or the release engine (the filled-in interest, the
 * duplicate Loan No., the rebuilt schedule) are ExistingLoanEntry's.
 */
class ExistingLoanRequest extends FormRequest
{
    public const REFUSAL = 'Adding an existing loan needs both the Data Import permission and the permission to create loans.';

    public const MEMBER_NOT_FOUND = 'Member not found.';

    /**
     * An amount written in a form Money::toCentavos() can't read (".75",
     * "12500.", "+500", "1e3"). ExistingLoanEntry refuses the same way.
     */
    public const AMOUNT_IN_FIGURES = 'Enter the %s in figures, like 12500 or 12500.50.';

    /**
     * The money fields, with the words their messages name them by.
     *
     * @var array<string, string>
     */
    public const MONEY_FIELDS = [
        'principal_amount' => 'loan amount',
        'interest_amount' => 'total interest',
        'processing_fee' => 'processing fee',
        'service_fee' => 'service fee',
        'other_fee_amount' => 'other fee',
        'principal_balance' => 'principal balance',
        'interest_balance' => 'interest balance',
    ];

    /** The largest amount the loan's money columns hold. */
    private const MAX_MONEY = '9999999999.99';

    /**
     * The member statuses that can't take an existing loan, in words. A
     * withdrawn or deceased member is NotAFormerMember's to refuse.
     *
     * @var array<string, string>
     */
    private const REFUSED_STATUSES = [
        'pending' => '%s is still waiting for their registration to be approved, so no loan can be added for them yet.',
        'rejected' => '%s was not approved as a member, so no loan can be added for them.',
        'inactive' => '%s is inactive, so no loan can be added for them.',
        'blacklisted' => '%s is blacklisted, so no loan can be added for them.',
    ];

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->can('imports:process') && $user->can('loans:create');
    }

    /** @throws AuthorizationException */
    protected function failedAuthorization(): void
    {
        throw new AuthorizationException(self::REFUSAL);
    }

    /**
     * Runs once the caller is authorized and before any rule: a member the
     * caller can't see, or one that doesn't exist, answers 404.
     */
    public function withValidator(Validator $validator): void
    {
        $id = WholeNumberId::from($this->input('borrower_id'));

        if ($id !== null && ! Borrower::query()->visibleTo($this->user())->whereKey($id)->exists()) {
            throw new NotFoundHttpException(self::MEMBER_NOT_FOUND);
        }

        $validator->after(function (Validator $validator): void {
            $other = $this->input('other_fee_amount');

            if ($validator->errors()->has('other_fee_amount') || ! is_numeric($other) || (Money::toCentavos($other) ?? 0) <= 0) {
                return;
            }

            if (trim((string) $this->input('other_fee_detail')) === '') {
                $validator->errors()->add('other_fee_detail', 'Describe the other fee. The disclosure statement lists every fee deducted at release.');
            }
        });
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $money = ['numeric', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/', 'max:'.self::MAX_MONEY];

        return [
            'borrower_id' => [
                'bail', 'required', 'integer',
                new NotAFormerMember,
                self::activeMemberRule(),
                new MemberHasBranch,
                new MemberBranchTakesNew(BranchWriteGuard::LOANS, $this->user()),
            ],
            'loan_product_id' => ['bail', 'required', 'integer', Rule::exists('loan_products', 'id')],
            // The previous loan no. from the coop's records, optional (CRM task
            // LLMP-1, D5). The loan's own number is the server's EXST- number;
            // a sent `loan_account_number` has no rule, so it is never read (D6).
            'external_loan_no' => ['nullable', 'string', 'max:50'],
            'purpose' => ['nullable', 'string', 'max:500'],
            'principal_amount' => ['required', ...$money, 'gt:0'],
            'interest_rate' => ['required', 'numeric', 'decimal:0,4', 'regex:/^\d+(\.\d{1,4})?$/', 'min:0', 'max:100'],
            'payment_frequency' => ['required', LoanFrequency::rule()],
            'term_in_months' => ['required', 'integer', 'min:1', 'max:'.LoanRowNormalizer::MAX_TERM_MONTHS],
            'date_released' => ['required', 'date', 'date_format:Y-m-d', 'before_or_equal:today'],
            'maturity_date' => ['nullable', 'date', 'date_format:Y-m-d', 'after:date_released'],
            'interest_amount' => ['nullable', ...$money, 'min:0'],
            'processing_fee' => ['nullable', ...$money, 'min:0'],
            'service_fee' => ['nullable', ...$money, 'min:0'],
            'other_fee_amount' => ['nullable', ...$money, 'min:0'],
            'other_fee_detail' => ['nullable', 'string', 'max:255'],
            'as_of_date' => ['required', 'date', 'date_format:Y-m-d', 'after_or_equal:date_released', 'before_or_equal:today'],
            'principal_balance' => ['required', ...$money, 'min:0', 'lte:principal_amount'],
            'interest_balance' => ['required', ...$money, 'min:0'],
            // "Save anyway" beside a likely duplicate (PossibleDuplicateLoan).
            PossibleDuplicateLoan::CONFIRM_FIELD => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $money = fn (string $words): array => [
            "{$words}.numeric" => 'Enter the %s as an amount in pesos, such as 1500.00.',
            "{$words}.decimal" => 'The %s can have at most two decimals (centavos).',
            "{$words}.regex" => self::AMOUNT_IN_FIGURES,
            "{$words}.max" => 'The %s can be at most ₱9,999,999,999.99.',
            "{$words}.min" => 'The %s can\'t be below ₱0.00.',
        ];

        $messages = [
            ...DateInputMessages::calendar([
                'date_released' => 'date released',
                'maturity_date' => 'maturity date',
                'as_of_date' => 'balances-as-of date',
            ]),
            'borrower_id.required' => 'Choose the member the loan belongs to.',
            'borrower_id.integer' => 'Choose the member the loan belongs to.',
            'loan_product_id.required' => 'Choose the loan product.',
            'loan_product_id.integer' => 'Choose the loan product.',
            'loan_product_id.exists' => 'Choose one of the loan products on file.',
            'external_loan_no.string' => 'Enter the previous loan no. from your records as text, or leave it blank.',
            'external_loan_no.max' => 'The previous loan no. can be at most 50 characters. A loan number is never cut short, since it tells one loan from another.',
            'purpose.string' => 'Enter the purpose as text.',
            'purpose.max' => 'The purpose can be at most 500 characters.',
            'principal_amount.required' => 'Enter the loan amount.',
            'principal_amount.gt' => 'The loan amount must be more than ₱0.00.',
            'interest_rate.required' => 'Enter the interest rate.',
            'interest_rate.numeric' => 'Enter the interest rate as a number, such as 3 or 2.5.',
            'interest_rate.decimal' => 'The interest rate can have at most four decimals.',
            'interest_rate.regex' => 'Enter the interest rate in figures, like 3 or 2.5.',
            'interest_rate.min' => 'The interest rate can\'t be below 0%.',
            'interest_rate.max' => 'The interest rate can be at most 100%.',
            'payment_frequency.required' => 'Choose the payment frequency.',
            'payment_frequency.in' => 'Choose daily, weekly, every 2 weeks, twice a month, monthly or upon maturity.',
            'term_in_months.required' => 'Enter the term in months.',
            'term_in_months.integer' => 'Enter the term as a whole number of months.',
            'term_in_months.min' => 'The term must be at least 1 month.',
            'term_in_months.max' => 'The term can be at most '.LoanRowNormalizer::MAX_TERM_MONTHS.' months.',
            'date_released.required' => 'Enter the date the loan was released.',
            'date_released.before_or_equal' => 'The date released can\'t be after today.',
            'maturity_date.after' => 'The maturity date must be after the date released.',
            'other_fee_detail.string' => 'Describe the other fee in words.',
            'other_fee_detail.max' => 'The other fee\'s description can be at most 255 characters.',
            'as_of_date.required' => 'Enter the date your record\'s balances are as of.',
            'as_of_date.after_or_equal' => 'The balances-as-of date can\'t be before the date released.',
            'as_of_date.before_or_equal' => 'The balances-as-of date can\'t be after today.',
            'principal_balance.required' => 'Enter the principal balance as of that date.',
            'principal_balance.lte' => 'The principal balance can\'t be more than the loan amount.',
            'interest_balance.required' => 'Enter the interest balance as of that date.',
            PossibleDuplicateLoan::CONFIRM_FIELD.'.boolean' => 'Say yes or no to saving beside the possible duplicate.',
        ];

        foreach (self::MONEY_FIELDS as $field => $words) {
            foreach ($money($field) as $key => $sentence) {
                $messages[$key] ??= sprintf($sentence, $words);
            }
        }

        return $messages;
    }

    /**
     * An approved member who can take a new loan: never one still waiting for
     * approval, rejected, inactive or blacklisted. Shared with the Existing
     * Loans Registration wizard's member step.
     */
    public static function activeMemberRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $member = Borrower::query()->whereKey((int) $value)->first(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code', 'status']);

            if ($member === null || ! isset(self::REFUSED_STATUSES[$member->status])) {
                return;
            }

            $fail(sprintf(self::REFUSED_STATUSES[$member->status], trim("{$member->full_name} ({$member->borrower_code})")));
        };
    }
}
