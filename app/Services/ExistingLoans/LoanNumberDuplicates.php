<?php

namespace App\Services\ExistingLoans;

use App\Models\Borrower;
use App\Models\Loan;
use App\Models\User;
use App\Services\BranchAccess;
use Illuminate\Validation\ValidationException;

/**
 * The duplicate previous loan no. rule every existing-loan path shares: the
 * Add Existing Loan quick entry (ExistingLoanEntry) and the Existing Loans
 * Registration wizard (plan §5, step 2). Compared trimmed and ignoring case,
 * against other loans' own numbers and against Lendy's own LN-, LA- and EXST-
 * numbers. The previous loan no. is optional since CRM task LLMP-1 (D5): a
 * blank one is checked against nothing.
 */
final class LoanNumberDuplicates
{
    /**
     * A previous loan no. already on file: another loan's own number, compared
     * trimmed and ignoring case, or a Lendy loan or application number.
     *
     * @throws ValidationException
     */
    public static function refuse(?string $loanNo, User $user): void
    {
        $loanNo = trim((string) $loanNo);

        if ($loanNo === '') {
            return;
        }

        $folded = mb_strtolower($loanNo);

        $existing = Loan::query()
            ->whereRaw('LOWER(TRIM(external_loan_no)) = ?', [$folded])
            ->orderBy('id')
            ->first(['id', 'borrower_id', 'branch_id', 'loan_account_number', 'external_loan_no', 'application_number']);

        if ($existing !== null) {
            $member = app(BranchAccess::class)->canSee($user, $existing->branch_id === null ? null : (int) $existing->branch_id)
                ? Borrower::query()->whereKey($existing->borrower_id)->first(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code'])
                : null;

            throw ValidationException::withMessages(['external_loan_no' => [sprintf(
                'Previous loan no. %s is already on file as %s%s.',
                $loanNo,
                $existing->displayNumber(),
                $member === null ? '' : ", for {$member->full_name} ({$member->borrower_code})",
            )]]);
        }

        $native = Loan::query()
            ->where(fn ($query) => $query
                ->whereRaw('LOWER(TRIM(loan_account_number)) = ?', [$folded])
                ->orWhereRaw('LOWER(TRIM(application_number)) = ?', [$folded]))
            ->exists();

        if ($native) {
            throw ValidationException::withMessages(['external_loan_no' => [
                "Previous loan no. {$loanNo} is a number Lendy already gave one of its own loans. Use the number from your records, or leave it blank.",
            ]]);
        }
    }
}
