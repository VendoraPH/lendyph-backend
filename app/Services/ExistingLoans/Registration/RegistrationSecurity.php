<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\Borrower;
use App\Models\Collateral;
use App\Models\CoMaker;
use App\Models\Loan;
use App\Models\User;
use App\Rules\NotAFormerMember;
use App\Services\BranchAccess;
use App\Services\CollateralAttacher;
use App\Services\CollateralPledgeGuard;
use App\Services\CollateralValuation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;

/**
 * Step 2's account officer, co-makers and collateral (plan §5), by the loan
 * form's rules, and their writes at Confirm & Save.
 *
 * - The account officer is active staff holding `loans:create` who can see
 *   the member's branch. A refusal names no one.
 * - Co-makers are member ids, as on the loan form (StoreLoanRequest): a
 *   member who was not rejected, never a withdrawn or deceased one
 *   (NotAFormerMember), never the loan's own member.
 * - Collateral is registered to the loan's member and held by no loan in
 *   Loan::PLEDGING_STATUSES (a defaulted loan counts). Pledging it needs
 *   `collaterals:update`, and a share capital pledge `share_capital:view`,
 *   as on the loan form.
 *
 * check() is plain reads, run on the step save and again on every plan. The
 * registration's own writes (pledge(), link()) run under the collateral row
 * locks Confirm & Save takes first, through CollateralAttacher and
 * CollateralPledgeGuard, so they write the loan form's attach audit rows.
 */
final class RegistrationSecurity
{
    public const OFFICER_REFUSAL = 'Choose an active staff member who can create loans in this member\'s branch as the account officer.';

    public const OWN_CO_MAKER = 'The member can\'t be a co-maker on their own loan.';

    public const CO_MAKER_NOT_FOUND = 'Each co-maker must be an existing member who was not rejected.';

    public const PLEDGE_PERMISSION = 'Pledging collateral needs the permission to update collaterals.';

    public const SHARE_CAPITAL_PERMISSION = 'Pledging share capital needs the permission to view share capital.';

    public const NOT_THIS_MEMBERS = 'This collateral is not registered to this loan\'s member.';

    /**
     * The unique index two Confirms race on when both name the same member as
     * a first-time co-maker (link()); RegistrationTransaction answers it with
     * RegistrationRegistrar::BUSY.
     */
    public const CO_MAKER_MEMBER_INDEX = 'co_makers_member_borrower_id_unique';

    public function __construct(private readonly BranchAccess $branches) {}

    /**
     * @param  array<string, mixed>  $details  step 2, as stored
     * @param  User|null  $writer  the user saving the step or confirming; null
     *                             on a read (preview), which checks the data,
     *                             not the reader's permissions
     *
     * @throws ValidationException
     */
    public function check(array $details, int $memberId, int $branchId, ?User $writer): void
    {
        $errors = [];

        $officerId = $details['account_officer_id'] ?? null;

        if ($officerId !== null && ! $this->isOfficer((int) $officerId, $branchId)) {
            $errors['account_officer_id'] = [self::OFFICER_REFUSAL];
        }

        foreach ($this->coMakerErrors(self::ids($details['co_maker_ids'] ?? []), $memberId, $writer) as $key => $message) {
            $errors[$key] = [$message];
        }

        foreach ($this->collateralErrors(self::ids($details['collateral_ids'] ?? []), $memberId, $writer) as $key => $message) {
            $errors[$key] = [$message];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Pledge each collateral to the registered loan, as the loan form's attach
     * does (CollateralAttacher::attachLocked(): ownership under the lock,
     * CollateralPledgeGuard::assertCollateralIsFree(), the server's value and
     * the `collateral_attached` audit row), then assert through
     * CollateralPledgeGuard::assertNoDoublePledge() that the loan, already
     * ongoing, is no second active holder.
     *
     * @param  EloquentCollection<int, Collateral>  $locked  CollateralAttacher::lock()'s rows, taken first in the transaction
     * @param  list<int>  $collateralIds  as entered
     *
     * @throws ValidationException on `collateral_ids.{i}` or `collateral_ids`
     */
    public function pledge(Loan $loan, EloquentCollection $locked, array $collateralIds, User $user): void
    {
        foreach ($collateralIds as $i => $collateralId) {
            try {
                CollateralAttacher::attachLocked($loan, $locked->get($collateralId), $user);
            } catch (ValidationException $refused) {
                throw ValidationException::withMessages(["collateral_ids.{$i}" => array_values($refused->errors())[0]]);
            }
        }

        try {
            CollateralPledgeGuard::assertNoDoublePledge($collateralIds, $loan);
        } catch (ValidationException $refused) {
            throw ValidationException::withMessages(['collateral_ids' => array_values($refused->errors())[0]]);
        }
    }

    /**
     * Link the co-makers, each by the co-maker record that stands for the
     * member (keyed on `member_borrower_id`, created on first use), as
     * LoanService::createLoan() links them, with `added_by` on each link.
     *
     * @param  list<int>  $memberIds
     */
    public function link(Loan $loan, array $memberIds, User $user): void
    {
        foreach ($memberIds as $memberId) {
            $member = Borrower::query()->findOrFail($memberId);

            $coMaker = CoMaker::firstOrCreate(
                ['member_borrower_id' => $member->id],
                [
                    'borrower_id' => $member->id,
                    'first_name' => $member->first_name,
                    'last_name' => $member->last_name,
                    'address' => $member->address,
                    'contact_number' => $member->contact_number,
                    'relationship_to_borrower' => 'other',
                    'status' => 'active',
                ],
            );

            $loan->coMakers()->syncWithoutDetaching([$coMaker->id => ['added_by' => $user->id]]);
        }
    }

    /**
     * The stored id list, as whole numbers.
     *
     * @return list<int>
     */
    public static function ids(mixed $ids): array
    {
        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    private function isOfficer(int $officerId, int $branchId): bool
    {
        $officer = User::query()->find($officerId);

        return $officer !== null
            && $officer->status === 'active'
            && $officer->can('loans:create')
            && $this->branches->canSee($officer, $branchId);
    }

    /**
     * @param  list<int>  $memberIds
     * @return array<string, string>
     */
    private function coMakerErrors(array $memberIds, int $memberId, ?User $writer): array
    {
        if ($memberIds === []) {
            return [];
        }

        $query = Borrower::query()->whereKey($memberIds)->where('status', '!=', 'rejected');

        if ($writer !== null) {
            $query->visibleTo($writer);
        }

        $members = $query->get(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code', 'status', 'membership_ended_on'])->keyBy('id');
        $errors = [];

        foreach ($memberIds as $i => $id) {
            $member = $members->get($id);

            $message = match (true) {
                $id === $memberId => self::OWN_CO_MAKER,
                $member === null => self::CO_MAKER_NOT_FOUND,
                $member->isFormerMember() => NotAFormerMember::messageFor($member, NotAFormerMember::AS_CO_MAKER),
                default => null,
            };

            if ($message !== null) {
                $errors["co_maker_ids.{$i}"] = $message;
            }
        }

        return $errors;
    }

    /**
     * @param  list<int>  $collateralIds
     * @return array<string, string>
     */
    private function collateralErrors(array $collateralIds, int $memberId, ?User $writer): array
    {
        if ($collateralIds === []) {
            return [];
        }

        if ($writer !== null && ! $writer->can('collaterals:update')) {
            return ['collateral_ids' => self::PLEDGE_PERMISSION];
        }

        $collaterals = Collateral::query()->whereKey($collateralIds)->with('collateralType')->get()->keyBy('id');

        // No loan yet: a probe whose id matches no loan, so every active
        // holder counts (CollateralPledgeGuard's own question and words).
        $probe = new Loan;
        $probe->id = 0;
        $errors = [];

        foreach ($collateralIds as $i => $id) {
            $collateral = $collaterals->get($id);

            if ($collateral === null || (int) $collateral->borrower_id !== $memberId) {
                $errors["collateral_ids.{$i}"] = self::NOT_THIS_MEMBERS;

                continue;
            }

            if ($writer !== null && CollateralValuation::isShareCapital($collateral) && ! $writer->can('share_capital:view')) {
                $errors["collateral_ids.{$i}"] = self::SHARE_CAPITAL_PERMISSION;

                continue;
            }

            try {
                CollateralPledgeGuard::assertCollateralIsFree($collateral, $probe);
            } catch (ValidationException $held) {
                $errors["collateral_ids.{$i}"] = (string) array_values($held->errors())[0][0];
            }
        }

        return $errors;
    }
}
