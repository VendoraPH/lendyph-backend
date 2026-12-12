<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Models\Borrower;
use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Models\User;
use App\Services\BranchAccess;
use App\Services\ExistingLoans\PossibleDuplicateLoan;
use App\Services\ExistingLoans\Registration\RegistrationPresenter;
use App\Services\ExistingLoans\Registration\RegistrationRegistrar;
use App\Services\LikePattern;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The Existing Loans Registration wizard (notes/existing-loans/plan.md §5),
 * behind `EXISTING_LOANS_ENABLED` (EnsureExistingLoansEnabled).
 *
 * - Reading drafts and previews needs `existing_loans:view`.
 * - Starting, saving and discarding a draft needs `existing_loans:create`;
 *   Confirm & Save also needs `loans:create` and `borrowers:view`.
 * - A documented reconciliation adjustment needs `existing_loans:reconcile`.
 *
 * A registration in a branch the caller can't see answers 404, as a missing
 * one does; a draft with no member yet is its creator's (or head office's).
 */
class ExistingLoanRegistrationController extends Controller
{
    public const VIEW_REFUSAL = 'Viewing existing loan registrations needs the permission to view existing loans.';

    public const CREATE_REFUSAL = 'Registering an existing loan needs the permission to create existing loans.';

    public const CONFIRM_REFUSAL = 'Registering an existing loan also needs the permissions to create loans and to view members.';

    public const RECONCILE_REFUSAL = 'Adding a reconciliation adjustment needs the permission to reconcile existing loans.';

    public const NOT_FOUND = 'Existing loan registration not found.';

    public const KEY_REQUIRED = 'This save needs an Idempotency-Key header (a UUID), so a second click never registers the loan twice.';

    public function __construct(
        private readonly RegistrationRegistrar $registrar,
        private readonly RegistrationPresenter $presenter,
        private readonly BranchAccess $branches,
    ) {}

    #[OA\Get(
        path: '/api/existing-loans/registrations',
        summary: 'List existing loan registrations',
        description: 'Drafts and registered loans in the caller\'s branches, newest first. `status` = draft, registered or discarded (default: draft and registered); `search` matches the loan\'s EXST- number or the previous loan no. Registered rows carry the loan\'s figures now (`total_outstanding`, `display_status_label`). Needs existing_loans:view.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The paginator envelope `{data, links, meta}`'),
            new OA\Response(response: 403, description: 'Missing existing_loans:view, in words'),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:view'], self::VIEW_REFUSAL);

        $filters = Validator::make($request->query(), [
            'status' => ['nullable', Rule::in(array_keys(ExistingLoanRegistration::STATUS_WORDS))],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [
            'status.in' => 'Choose draft, registered or discarded.',
            'search.max' => 'Search with at most 100 characters.',
            'per_page.integer' => 'Rows per page must be a whole number from 1 to 100.',
            'per_page.min' => 'Rows per page must be a whole number from 1 to 100.',
            'per_page.max' => 'Rows per page must be a whole number from 1 to 100.',
        ])->validate();

        $query = $this->visible(ExistingLoanRegistration::query(), $user);

        isset($filters['status'])
            ? $query->where('status', $filters['status'])
            : $query->whereIn('status', [ExistingLoanRegistration::STATUS_DRAFT, ExistingLoanRegistration::STATUS_REGISTERED]);

        if (($filters['search'] ?? '') !== '') {
            // The JSON value compares as binary text, so both sides are lowered.
            $pattern = LikePattern::contains(mb_strtolower(trim((string) $filters['search'])));
            $query->where(fn (Builder $q) => $q
                ->whereRaw("LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.details.external_loan_no'))) LIKE ?", [$pattern])
                ->orWhereHas('loan', fn (Builder $loan) => $loan->where(fn (Builder $numbers) => $numbers
                    ->where('external_loan_no', 'like', $pattern)
                    ->orWhere('loan_account_number', 'like', $pattern))));
        }

        $page = $query->orderByDesc('updated_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25));

        $loans = Loan::query()
            ->whereIn('id', $page->getCollection()->pluck('loan_id')->filter()->all())
            ->with('openSchedules')
            ->get()
            ->keyBy('id');

        $page->setCollection($page->getCollection()->map(
            fn (ExistingLoanRegistration $r): array => $this->presenter->row($r, $r->loan_id === null ? null : $loans->get($r->loan_id)),
        ));

        return JsonResource::collection($page)->response();
    }

    #[OA\Post(
        path: '/api/existing-loans/registrations',
        summary: 'Start an existing loan registration draft',
        description: 'An empty draft. A draft is never a loan. Needs existing_loans:create.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: '`{message, data}`: the draft'),
            new OA\Response(response: 403, description: 'Missing existing_loans:create, in words'),
        ],
    )]
    public function store(Request $request): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:create'], self::CREATE_REFUSAL);

        return response()->json([
            'message' => 'Draft started.',
            'data' => $this->presenter->draft($this->registrar->start($user)),
        ], 201);
    }

    #[OA\Get(
        path: '/api/existing-loans/registrations/{registration}',
        summary: 'Show an existing loan registration',
        description: 'The draft as saved: `steps` (each step\'s entries), `completed_steps`, `confirmed`, the adjustments, the registration fee (list amount), whether the opening-balances question applies, `account_officer` ({id, name} or null) and `catalog_fees` (the Settings → Fees rules step 3 can pick for the saved terms, each {fee_id, name, type, type_label, amount, calculation, calculation_label}). Needs existing_loans:view.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '`{data}`'),
            new OA\Response(response: 404, description: 'Missing, or in a branch the caller can\'t see'),
        ],
    )]
    public function show(Request $request, int $registration): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:view'], self::VIEW_REFUSAL);

        return response()->json(['data' => $this->presenter->draft($this->find($registration, $user))]);
    }

    #[OA\Put(
        path: '/api/existing-loans/registrations/{registration}/steps/{step}',
        summary: 'Save one step of an existing loan registration',
        description: 'Steps: `member` {borrower_id}; `details` {external_loan_no? (the previous loan no. from the coop\'s records; the loan\'s own number is the EXST- number given at Confirm & Save, GET /api/existing-loans/next-number previews it, and a sent loan_account_number is ignored), loan_product_id, principal_amount, interest_rate, term, frequency, date_released, as_of_date, purpose?, account_officer_id?, scb_amount?, first_payment_date?, co_maker_ids? (member ids), collateral_ids?, confirm_duplicate? (true to save beside a likely duplicate: the same member\'s existing or imported loan released the same day for the same amount answers 422 with `code` = possible_duplicate, `errors.possible_duplicate` and `duplicate_of.display_number` otherwise)}: the first payment date is the first due date (after the release date, at most 2 periods after it; an upon-maturity loan\'s is its maturity date), later monthly dates keep its day, capped at month end; the account officer is active staff holding loans:create in the member\'s branch; co-makers and collateral follow the loan form\'s rules (collateral needs collaterals:update) and are linked at Confirm & Save; `fees` {items: [{fee_id, status} for a Settings → Fees rule, worked out by the server, or {name, type, amount, status}]}; `schedule` {rows: [{period_number, due_date, principal_due, interest_due}] or null}; `payments` {payments: [{payment_date, amount, method, reference_number?, remarks?}], penalties: [{period_number, charged_on, amount, remarks?}]}; `reconciliation` {recorded: {principal, interest, penalty, insurance}}. Money in pesos (2 decimals), dates YYYY-MM-DD. Any save clears the confirmed balances. Needs existing_loans:create.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '`{message, data, notices}`; `notices` says when a terms change re-made the schedule'),
            new OA\Response(response: 404, description: 'Unknown step, a registration or member the caller can\'t see'),
            new OA\Response(response: 422, description: 'In words, keyed by field; a reconciliation mismatch names each component'),
        ],
    )]
    public function saveStep(Request $request, int $registration, string $step): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:create'], self::CREATE_REFUSAL);

        if (! in_array($step, ExistingLoanRegistration::STEPS, true)) {
            throw new NotFoundHttpException('Unknown step.');
        }

        $found = $this->find($registration, $user);

        if ($step === 'member') {
            $memberId = $request->input('borrower_id');

            if (is_numeric($memberId) && ! Borrower::query()->visibleTo($user)->whereKey((int) $memberId)->exists()) {
                throw new NotFoundHttpException(ExistingLoanRequest::MEMBER_NOT_FOUND);
            }
        }

        $notices = $this->registrar->saveStep($found, $step, $request->all(), $user);

        return response()->json([
            'message' => 'Saved.',
            'data' => $this->presenter->draft($found->refresh()),
            'notices' => $notices,
        ]);
    }

    #[OA\Post(
        path: '/api/existing-loans/registrations/{registration}/preview',
        summary: 'Preview an existing loan registration',
        description: 'Replays the saved steps through the real engine in a transaction that is always rolled back: `schedule` (original, adjusted, totals), `fees`, `payments` (each one\'s allocation), `periods`, `figures`, `computed_before_adjustments` and `reconciliation`. Writes nothing. Needs existing_loans:view.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '`{data}`'),
            new OA\Response(response: 404, description: 'Missing, or in a branch the caller can\'t see'),
            new OA\Response(response: 409, description: 'The draft is already registered: "This draft is already registered as <display number>."'),
            new OA\Response(response: 422, description: 'A step missing or no longer valid, in words'),
        ],
    )]
    public function preview(Request $request, int $registration): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:view'], self::VIEW_REFUSAL);
        $found = $this->find($registration, $user);
        ['plan' => $plan, 'replay' => $replay] = $this->registrar->replay($found, $user);

        return response()->json(['data' => $this->presenter->preview($found, $plan, $replay)]);
    }

    #[OA\Post(
        path: '/api/existing-loans/registrations/{registration}/adjustments',
        summary: 'Add a documented reconciliation adjustment',
        description: '{component: principal|interest|penalty|insurance, recorded, reason (10–500 characters), document_id (one of the member\'s documents)}. Replaces the component\'s earlier one; the balances need comparing again. Needs existing_loans:reconcile.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: '`{message, data}`: component, computed, recorded, difference'),
            new OA\Response(response: 403, description: 'Missing existing_loans:reconcile, in words'),
            new OA\Response(response: 422, description: 'In words'),
        ],
    )]
    public function storeAdjustment(Request $request, int $registration): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:reconcile'], self::RECONCILE_REFUSAL);
        $found = $this->find($registration, $user);

        $validated = Validator::make($request->all(), [
            'component' => ['required', Rule::in(ExistingLoanAdjustment::COMPONENTS)],
            'recorded' => ['required', 'numeric', 'decimal:0,2', 'regex:/^\d+(\.\d{1,2})?$/', 'max:9999999999.99'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'document_id' => ['required', 'integer'],
        ], [
            'component.required' => 'Choose the balance being adjusted.',
            'component.in' => 'Choose principal balance, unpaid interest, unpaid penalty or insurance premium owed.',
            'recorded.required' => 'Enter the balance your record shows.',
            'recorded.numeric' => 'Enter the balance as an amount in pesos, such as 1500.00.',
            'recorded.decimal' => 'The balance can have at most two decimals (centavos).',
            'recorded.regex' => 'Enter the balance in figures, like 12500 or 12500.50.',
            'recorded.max' => 'The balance can be at most ₱9,999,999,999.99.',
            'reason.required' => 'Say why the record differs from what Lendy works out.',
            'reason.min' => 'Say why the record differs, in at least 10 characters.',
            'reason.max' => 'The reason can be at most 500 characters.',
            'document_id.required' => 'Attach the document that shows the record\'s balance.',
            'document_id.integer' => 'Attach the document that shows the record\'s balance.',
        ])->validate();

        $adjustment = $this->registrar->saveAdjustment($found, $validated, $user);

        return response()->json(['message' => 'Adjustment saved.', 'data' => $this->presenter->adjustment($adjustment)], 201);
    }

    public function destroyAdjustment(Request $request, int $registration, int $adjustment): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:reconcile'], self::RECONCILE_REFUSAL);
        $found = $this->find($registration, $user);
        $row = ExistingLoanAdjustment::query()->where('registration_id', $found->id)->find($adjustment)
            ?? throw new NotFoundHttpException('Adjustment not found.');

        $this->registrar->removeAdjustment($found, $row, $user);

        return response()->json(['message' => 'Adjustment removed.']);
    }

    #[OA\Delete(
        path: '/api/existing-loans/registrations/{registration}',
        summary: 'Discard an existing loan registration draft',
        description: 'A registered loan can\'t be discarded (422). Needs existing_loans:create.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '`{message}`'),
            new OA\Response(response: 422, description: 'Already registered or discarded, in words'),
        ],
    )]
    public function destroy(Request $request, int $registration): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:create'], self::CREATE_REFUSAL);
        $this->registrar->discard($this->find($registration, $user), $user);

        return response()->json(['message' => 'Draft discarded.']);
    }

    #[OA\Post(
        path: '/api/existing-loans/registrations/{registration}/confirm',
        summary: 'Confirm & Save an existing loan registration',
        description: 'Header `Idempotency-Key` (a UUID) is required; the same key answers the first save again (`Idempotent-Replayed: true`). Body: `in_opening_balances` (true or false), required once the opening balances are finalised; `confirm_duplicate` (true to save beside a likely duplicate). The same member already holding an existing or imported loan released on the same date for the same amount answers 422 with `code` = possible_duplicate, `errors.possible_duplicate` and `duplicate_of.display_number`, unless this body or the details step (for that same loan) carried `confirm_duplicate: true`; a loan saved anyway says so in its audit row. Writes the loan (Ongoing, `registration_source` = existing_loan), its schedule, history, opening-position journal, billable event and audit row in one transaction, or nothing. Needs existing_loans:create, loans:create and borrowers:view.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: '`{message, data: {id, display_number, registration_id}}`: `display_number` is the loan\'s EXST- number, given when the save commits'),
            new OA\Response(response: 409, description: 'The balances changed since they were confirmed, the draft was registered under another key, the same previous loan no. registered at the same moment, or another registration being saved at that moment ("Save again."); nothing written'),
            new OA\Response(response: 422, description: 'In words; `code` = possible_duplicate for a likely duplicate'),
        ],
    )]
    public function confirm(Request $request, int $registration): JsonResponse
    {
        $user = $this->authorizeTo($request, ['existing_loans:create'], self::CREATE_REFUSAL);
        $this->authorizeTo($request, ['loans:create', 'borrowers:view'], self::CONFIRM_REFUSAL);
        $found = $this->find($registration, $user);

        $validated = Validator::make([
            'idempotency_key' => $request->header('Idempotency-Key'),
            'in_opening_balances' => $request->input('in_opening_balances'),
            PossibleDuplicateLoan::CONFIRM_FIELD => $request->input(PossibleDuplicateLoan::CONFIRM_FIELD),
        ], [
            'idempotency_key' => ['required', 'uuid'],
            'in_opening_balances' => ['nullable', 'boolean'],
            PossibleDuplicateLoan::CONFIRM_FIELD => ['nullable', 'boolean'],
        ], [
            PossibleDuplicateLoan::CONFIRM_FIELD.'.boolean' => 'Say yes or no to saving beside the possible duplicate.',
            'idempotency_key.required' => self::KEY_REQUIRED,
            'idempotency_key.uuid' => self::KEY_REQUIRED,
            'in_opening_balances.boolean' => 'Answer yes or no: is this loan\'s balance already in the opening balances?',
        ])->validate();

        $answer = $validated['in_opening_balances'] ?? null;

        ['loan' => $loan, 'replayed' => $replayed] = $this->registrar->register(
            $found,
            strtolower((string) $validated['idempotency_key']),
            $answer === null ? null : filter_var($answer, FILTER_VALIDATE_BOOL),
            $user,
            filter_var($validated[PossibleDuplicateLoan::CONFIRM_FIELD] ?? false, FILTER_VALIDATE_BOOL),
        );

        $display = $loan->displayNumber();

        return response()->json([
            'message' => "Existing loan {$display} registered.",
            'data' => ['id' => $loan->id, 'display_number' => $display, 'registration_id' => $found->id],
        ], 201, $replayed ? ['Idempotent-Replayed' => 'true'] : []);
    }

    /**
     * @param  list<string>  $permissions  all required
     *
     * @throws AuthorizationException
     */
    private function authorizeTo(Request $request, array $permissions, string $refusal): User
    {
        /** @var User $user */
        $user = $request->user();

        foreach ($permissions as $permission) {
            if (! $user->can($permission)) {
                throw new AuthorizationException($refusal);
            }
        }

        return $user;
    }

    private function find(int $id, User $user): ExistingLoanRegistration
    {
        return $this->visible(ExistingLoanRegistration::query(), $user)->whereKey($id)->first()
            ?? throw new NotFoundHttpException(self::NOT_FOUND);
    }

    /**
     * @param  Builder<ExistingLoanRegistration>  $query
     * @return Builder<ExistingLoanRegistration>
     */
    private function visible(Builder $query, User $user): Builder
    {
        $branchIds = $this->branches->for($user);

        if ($branchIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn('branch_id', $branchIds)
            ->orWhere(fn (Builder $none) => $none->whereNull('branch_id')->where('created_by', $user->id)));
    }
}
