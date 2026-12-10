<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\ListStaffRequest;
use App\Http\Resources\StaffResource;
use App\Models\Borrower;
use App\Models\Role;
use App\Models\User;
use App\Services\Amla\Foundation\AmlaAccess;
use App\Services\BranchAccess;
use App\Services\LikePattern;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use OpenApi\Attributes as OA;

/**
 * The staff list behind the account-officer pickers (new loan, restructure,
 * loan detail).
 *
 * Those pickers used to read `GET /api/users`, which only admin and
 * super_admin may call, so every loan officer saw an empty list. This is the
 * narrow alternative: names and ids of active staff, for anyone who can create,
 * edit or restructure a loan, the Chairman/Chairwoman's edit at their approval
 * step included. It is NOT a second way into user management —
 * see ListStaffRequest for the gate and StaffResource for why the row is two
 * keys.
 */
class StaffController extends Controller
{
    #[OA\Get(
        path: '/api/staff',
        summary: 'List active staff for account-officer pickers',
        description: 'Active users only, as `{id, full_name}` — the same `full_name` a loan returns for '
            .'`account_officer`. Allowed for any caller holding `loans:create`, `loans:update`, '
            .'`loans:restructure` or `loans:edit_in_approval` (the new-loan, loan-detail and restructure pickers, '
            .'and the Chairman/Chairwoman\'s edit at their approval step), or with `for=savings` '
            .'`savings:create` (the savings opening form\'s account officer), with `for=origination` '
            .'`loan_origination:update`, listing only the active holders of `loan_origination:update` '
            .'(the online applications\' assign picker), or with `for=amla_cases` `amla:cases` and '
            .'`branches:view_all`, listing only the active staff holding both (the AMLA case assignee picker), or with `for=existing_loans` '
            .'and `borrower_id` `existing_loans:create`, listing only the active holders of `loans:create` who work in that member\'s '
            .'branch or see every branch (the Existing Loans wizard\'s account officer); this is not user '
            .'management and does not require `users:view`. `search` matches first name, last '
            .'name or "first last", never username or email. Ordered by first name, last name, then id. '
            .'`per_page` is clamped to 1..100.',
        tags: ['Staff'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'for', in: 'query', required: false, description: '`savings`: the savings opening form; also allowed with `savings:create`. `origination`: the online applications\' assign picker; needs `loan_origination:update` and lists only its holders. `amla_cases`: the AMLA case assignee picker; only with `amla:cases` and `branches:view_all`. `existing_loans`: the Existing Loans wizard\'s account officer; needs `existing_loans:create` and `borrower_id`.', schema: new OA\Schema(type: 'string', enum: ['savings', 'origination', 'amla_cases', 'existing_loans'])),
            new OA\Parameter(name: 'borrower_id', in: 'query', required: false, description: 'With `for=existing_loans`, required: the member, one in the caller\'s branches (422 otherwise); the rows are the staff who can see that member\'s branch.', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'search', in: 'query', required: false, description: 'Matches first name, last name, or "first last". Max 100 characters.', schema: new OA\Schema(type: 'string', maxLength: 100)),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 15, minimum: 1, maximum: 100)),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Paginated active staff',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/Staff')),
                    new OA\Property(property: 'links', type: 'object', properties: [
                        new OA\Property(property: 'first', type: 'string', nullable: true),
                        new OA\Property(property: 'last', type: 'string', nullable: true),
                        new OA\Property(property: 'prev', type: 'string', nullable: true),
                        new OA\Property(property: 'next', type: 'string', nullable: true),
                    ]),
                    new OA\Property(property: 'meta', type: 'object', properties: [
                        new OA\Property(property: 'current_page', type: 'integer'),
                        new OA\Property(property: 'from', type: 'integer', nullable: true),
                        new OA\Property(property: 'last_page', type: 'integer'),
                        new OA\Property(property: 'path', type: 'string'),
                        new OA\Property(property: 'per_page', type: 'integer'),
                        new OA\Property(property: 'to', type: 'integer', nullable: true),
                        new OA\Property(property: 'total', type: 'integer'),
                    ]),
                ]),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Holds none of loans:create, loans:update, loans:restructure or loans:edit_in_approval (nor savings:create with for=savings); with for=origination, lacks loan_origination:update; with for=amla_cases, lacks amla:cases or branches:view_all'),
            new OA\Response(response: 422, description: 'Validation error'),
        ],
    )]
    public function index(ListStaffRequest $request): AnonymousResourceCollection
    {
        $search = $request->validated('search');

        $staff = User::query()
            ->active()
            // Staff sharing one of the caller's branches (all of them with
            // `branches:view_all`). The Existing Loans picker is scoped by its
            // member instead (the member is in one of the caller's branches),
            // so it lists exactly whom the wizard's step 2 accepts.
            ->when($request->existingLoansBorrowerId() === null, fn (Builder $query) => $query->visibleTo($request->user()))
            // The online applications' assign picker lists only who could be
            // assigned: holders of `loan_origination:update` through an
            // active role (admin and super_admin always count) or directly.
            ->when($request->forOrigination(), fn (Builder $query) => $query->where(fn (Builder $users) => $users
                ->whereHas('roles', fn (Builder $roles) => $roles
                    ->where(fn (Builder $active) => $active->where('roles.is_active', true)->orWhereIn('roles.name', Role::PROTECTED_KEYS))
                    ->whereHas('permissions', fn (Builder $p) => $p->where('name', 'loan_origination:update')))
                ->orWhereHas('permissions', fn (Builder $p) => $p->where('name', 'loan_origination:update'))))
            // Only what StaffResource emits (full_name is built from the two
            // name columns), so nothing else is even read into memory.
            ->select(['id', 'first_name', 'last_name'])
            // Names only — deliberately NOT username or email. Searching a
            // field the response does not return turns the filter into an
            // oracle for it: `?search=gmail` would reveal who has a gmail
            // address to a caller who is not allowed to see addresses.
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = LikePattern::contains($search);

                $query->where(fn (Builder $q) => $q
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]));
            })
            // The AMLA case assignee picker lists only the staff a case can
            // be assigned to (CaseRecords::assign()'s rule).
            ->when($request->forAmlaCases(), fn (Builder $query) => $query->whereIn('id', $this->amlaCaseHolderIds()))
            // The Existing Loans wizard's account officer: who could create
            // the loan in the member's branch.
            ->when($request->existingLoansBorrowerId() !== null, fn (Builder $query) => $query->whereIn('id', $this->loanCreatorIdsFor((int) $request->existingLoansBorrowerId())))
            ->orderBy('first_name')
            ->orderBy('last_name')
            // Tiebreak on the key: two staff can share a name, and a page must
            // never repeat or skip one. See DeterministicPaginationTest.
            ->orderBy('id')
            ->paginate($request->perPage());

        return StaffResource::collection($staff);
    }

    /**
     * Active staff holding `loans:create` (through an active role, or
     * super_admin) who can see the member's branch: assigned to it, or
     * holding `branches:view_all`. The same rule as the wizard's step 2
     * (RegistrationSecurity::isOfficer()), so the picker lists exactly whom a
     * save accepts. As amlaCaseHolderIds(), Spatie's scopes narrow the
     * candidates and `can()` decides.
     *
     * @return list<int>
     */
    private function loanCreatorIdsFor(int $borrowerId): array
    {
        $branchId = Borrower::query()->whereKey($borrowerId)->value('branch_id');
        $access = app(BranchAccess::class);

        return User::query()
            ->active()
            ->where(fn (Builder $q) => $q
                ->whereIn('id', User::permission('loans:create')->select('users.id'))
                ->orWhereIn('id', User::role('super_admin')->select('users.id')))
            ->with('roles.permissions', 'permissions', 'branches')
            ->get()
            ->filter(fn (User $user) => $user->can('loans:create') && $access->canSee($user, $branchId === null ? null : (int) $branchId))
            ->map(fn (User $user) => (int) $user->id)
            ->values()
            ->all();
    }

    /**
     * Active staff holding `amla:cases` with `branches:view_all`, through an
     * active role (or super_admin). Spatie's scopes narrow the candidates in
     * SQL; each is then checked with `can()`, which honours deactivated roles
     * and Gate::before.
     *
     * @return list<int>
     */
    private function amlaCaseHolderIds(): array
    {
        return User::query()
            ->active()
            ->where(fn (Builder $q) => $q
                ->whereIn('id', User::permission(AmlaAccess::CASES)->select('users.id'))
                ->orWhereIn('id', User::role('super_admin')->select('users.id')))
            ->with('roles.permissions', 'permissions')
            ->get()
            ->filter(fn (User $user) => $user->can(AmlaAccess::CASES) && $user->can(BranchAccess::VIEW_ALL))
            ->map(fn (User $user) => (int) $user->id)
            ->values()
            ->all();
    }
}
