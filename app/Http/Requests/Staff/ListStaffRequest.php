<?php

namespace App\Http\Requests\Staff;

use App\Services\Amla\Foundation\AmlaAccess;
use App\Services\BranchAccess;
use App\Services\LoanApprovalEditService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Authorisation and filters for `GET /api/staff`, the account-officer picker.
 *
 * This is deliberately NOT user management. `GET /api/users` stays behind
 * `users:view`, which only admin and super_admin hold; this endpoint exists so
 * whoever can create, edit or restructure a loan can choose its account
 * officer without being able to read the users list. That is why it:
 *
 *  - gates on `loans:create`, `loans:update`, `loans:restructure` OR
 *    `loans:edit_in_approval` rather than a `users:*` permission — one per
 *    form with an officer picker: the new-loan form needs `loans:create`,
 *    `AssignAccountOfficerRequest` needs `loans:update`,
 *    `RestructureLoanRequest` needs `loans:restructure`, and the
 *    Chairman/Chairwoman's edit at their approval step
 *    (`ApprovalEditLoanRequest`) needs `loans:edit_in_approval`; a role may
 *    hold any one of them alone (the seeded `loan_processor` holds only
 *    `loans:update`, the Chair's `bod1` only `loans:edit_in_approval`);
 *  - answers a refusal with an ordinary 403. Existence masking belongs to the
 *    `users.*` routes, whose `{user}` binding is an oracle; a list that binds
 *    nothing has nothing to conceal.
 *
 * `?for=savings` (gap round S4) also lets a caller holding `savings:create`
 * read it, for the account officer on the savings opening form
 * (OpenSavingsAccountRequest needs `savings:create`). The rows are the same
 * names-only list of active staff in the caller's branches; without the
 * parameter the loan rule above is unchanged.
 *
 * `?for=amla_cases` (AMLA-B8) is the AMLA case assignee picker: only a
 * caller holding `amla:cases` with `branches:view_all` may ask (the loan
 * permissions don't open it, since it names who works compliance), and the
 * rows are narrowed to the staff a case can be assigned to (see
 * StaffController). Names only, like every other row.
 *
 * `?for=origination` (Phase 6, LO-B3) is the online applications' assign
 * picker: the caller needs `loan_origination:update`, and the rows are only
 * the staff who could be assigned, the active holders of
 * `loan_origination:update` in the caller's branches (StaffController).
 * Holding a loan permission doesn't open it, since its rows differ.
 *
 * `?for=existing_loans&borrower_id=` (Existing Loans wizard, step 2) is the
 * registration's account-officer picker: the caller needs
 * `existing_loans:create`, the member must be in one of the caller's branches
 * (422 otherwise, as for any branch-scoped id), and the rows are only the
 * active staff holding `loans:create` who can see the member's branch
 * (StaffController). Names only, like every other row.
 *
 * `$this->authorize()` in the controller takes one ability, hence a
 * FormRequest for the `canAny()`.
 */
class ListStaffRequest extends FormRequest
{
    /** The one form outside lending with an officer picker: opening a savings account. */
    public const FOR_SAVINGS = 'savings';

    /** The AMLA case assignee picker. */
    public const FOR_AMLA_CASES = 'amla_cases';

    /** The online applications' assign picker (LO-B3). */
    public const FOR_ORIGINATION = 'origination';

    /** The Existing Loans wizard's account-officer picker. */
    public const FOR_EXISTING_LOANS = 'existing_loans';

    private const FOR_WORDS = 'The staff list can be asked for the savings opening form (for=savings), the AMLA case assignee (for=amla_cases), the online applications\' assign picker (for=origination) or an existing loan\'s account officer (for=existing_loans), or without any of them.';

    public function authorize(): bool
    {
        $user = $this->user();

        if ($this->forAmlaCases()) {
            return $user->can(AmlaAccess::CASES) && $user->can(BranchAccess::VIEW_ALL);
        }

        if ($this->query('for') === self::FOR_ORIGINATION) {
            return $user->can('loan_origination:update');
        }

        if ($this->query('for') === self::FOR_EXISTING_LOANS) {
            return $user->can('existing_loans:create');
        }

        return $user->canAny(['loans:create', 'loans:update', 'loans:restructure', LoanApprovalEditService::PERMISSION])
            || ($this->query('for') === self::FOR_SAVINGS && $user->can('savings:create'));
    }

    /** Whether this is the AMLA case assignee picker. */
    public function forAmlaCases(): bool
    {
        return $this->query('for') === self::FOR_AMLA_CASES;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'for' => ['nullable', 'string', 'in:'.implode(',', [self::FOR_SAVINGS, self::FOR_AMLA_CASES, self::FOR_ORIGINATION, self::FOR_EXISTING_LOANS])],
            'borrower_id' => [
                Rule::requiredIf(fn (): bool => $this->query('for') === self::FOR_EXISTING_LOANS),
                'integer',
                app(BranchAccess::class)->constrainExists(Rule::exists('borrowers', 'id'), $this->user()),
            ],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'for.string' => self::FOR_WORDS,
            'for.in' => self::FOR_WORDS,
            'borrower_id.required' => 'Choose the member first: the account officer is picked from the member\'s branch.',
            'borrower_id.integer' => 'Choose one of the members in your branches.',
            'borrower_id.exists' => 'Choose one of the members in your branches.',
        ];
    }

    public function forOrigination(): bool
    {
        return $this->validated('for') === self::FOR_ORIGINATION;
    }

    /** The member whose branch the wizard's account officer comes from, or null for any other list. */
    public function existingLoansBorrowerId(): ?int
    {
        return $this->validated('for') === self::FOR_EXISTING_LOANS ? (int) $this->validated('borrower_id') : null;
    }

    /**
     * The requested page size, clamped to 1..100 like every other list.
     */
    public function perPage(): int
    {
        return min(max((int) ($this->validated('per_page') ?? 15), 1), 100);
    }
}
