<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\LoanApprovalStep;
use App\Models\Role;
use App\Models\User;
use App\Services\LoanApprovalChainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use OpenApi\Attributes as OA;

/**
 * The server-side loan approval chain.
 *
 * Replaces the browser-local `loan-approval-{id}` localStorage state that used
 * to hold every intermediate BOD signoff, so approvals cross devices and reach
 * the audit log. The response is shaped to the loan detail page's existing
 * `ApprovalState` / `ApprovalStep` / `RevisionRound` interfaces — notably
 * `index` rather than `step_order`, and `acted_by` as a display name.
 */
class LoanApprovalStepController extends Controller
{
    /** `step_id` refused in words. */
    private const STEP_ID_MESSAGES = [
        'step_id.integer' => 'Name the approval step by its number (`steps[].id`). Reload the loan.',
        'step_id.min' => 'Name the approval step by its number (`steps[].id`). Reload the loan.',
    ];

    public function __construct(private LoanApprovalChainService $chain) {}

    #[OA\Get(
        path: '/api/loans/{loan}/approval-steps',
        summary: "Get a loan's approval chain",
        description: 'Returns the current revision round and every frozen earlier round. `can_act` answers whether the REQUESTING user may act on that step right now — role, step status and loan status combined.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'loan', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Approval chain state',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'current_steps', type: 'array', items: new OA\Items(ref: '#/components/schemas/LoanApprovalStep')),
                                new OA\Property(
                                    property: 'rounds',
                                    type: 'array',
                                    description: 'Frozen earlier revision rounds, oldest first.',
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'round', type: 'integer', example: 1),
                                            new OA\Property(property: 'sent_back_by', type: 'string', nullable: true),
                                            new OA\Property(property: 'sent_back_at', type: 'string', nullable: true),
                                            new OA\Property(property: 'sent_back_remarks', type: 'string', nullable: true),
                                            new OA\Property(property: 'steps', type: 'array', items: new OA\Items(ref: '#/components/schemas/LoanApprovalStep')),
                                        ],
                                        type: 'object',
                                    ),
                                ),
                                new OA\Property(
                                    property: 'left_out_steps',
                                    type: 'array',
                                    description: "Steps of the loan's own chain copy that its minimum principal left out of the current round, in chain order. Empty when nothing was left out, and for a loan whose chain carried no minimum. A restructure is measured by the amount restructured.",
                                    items: new OA\Items(
                                        properties: [
                                            new OA\Property(property: 'step_id', type: 'string', example: 'head-office'),
                                            new OA\Property(property: 'after_step_id', type: 'string', nullable: true, example: 'first-review', description: 'The kept step it follows in the chain copy (a `current_steps[].step_id`), or null when no kept step comes before it.'),
                                            new OA\Property(property: 'name', type: 'string', example: 'Head Office'),
                                            new OA\Property(property: 'min_principal', type: 'string', example: '50000.00'),
                                            new OA\Property(property: 'description', type: 'string', example: "Skipped: the ₱50,000.00 minimum is above this loan's ₱10,000.00."),
                                        ],
                                        type: 'object',
                                    ),
                                ),
                            ],
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ],
    )]
    public function index(Request $request, Loan $loan): JsonResponse
    {
        $this->authorize('loans:view');

        return response()->json(['data' => $this->state($loan, $request->user())]);
    }

    #[OA\Patch(
        path: '/api/loans/{loan}/approval-steps/{approvalStep}/approve',
        summary: 'Sign off the pending approval step',
        description: "Marks the step approved and advances the chain by one. When the next step is the chain's `release` step this also runs the `for_review` → `approved` loan transition, so `loans.status` stays authoritative. Also the re-submit path after a send-back.",
        tags: ['Loans'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'loan', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'approvalStep', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'remarks', type: 'string', nullable: true, maxLength: 2000),
                    new OA\Property(property: 'step_id', type: 'integer', nullable: true, description: 'The step the screen showed as pending (`steps[].id`, the same row as the URL). When sent and that step isn\'t the one waiting any more, 409 in words: "That approval step isn\'t waiting any more: the loan is now at the \"{step}\" step. Reload it." Absent: no check (older screens).'),
                    new OA\Property(property: 'forward_to_user_id', type: 'integer', nullable: true, description: 'Forward the next step to this user (GET /loans/{loan}/approval/forward-candidates lists who). Checked against the next step: active, holding its role (active) and `loans:view`, seeing the loan\'s branch, not the caller, not the restructure\'s creator on the last approve step, and holding `loans:release` on the release step. Otherwise 422 on this field, in words.'),
                ],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Step approved'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: "Requesting user does not hold the step's role"),
            new OA\Response(response: 404, description: 'Step does not belong to this loan'),
            new OA\Response(response: 409, description: 'Another decision on this loan (a step sign-off, a send-back, or a direct approve or reject) was saved at the same time, or the write deadlocked; nothing was written and nobody was notified. Message: "Another change to this loan was saved at the same time. Reload and try again." Also a sent `step_id` that isn\'t the step waiting any more, in words naming the step the loan is at now.'),
            new OA\Response(response: 422, description: 'Step is not pending, loan is not in for_review, `forward_to_user_id` can\'t be given the next step, or (on `deductions`) deductions that, with the Settings fees its release would add, carry more than one insurance premium. In words, as POST /api/loans words it, plus "Send it back so its deductions can be fixed." when a premium typed on the application has to go (not on a re-submit, whose submitter can edit the loan): "This product already charges an insurance premium (₱750.00, from Fees settings). Remove the one typed in the deductions. Send it back so its deductions can be fixed."'),
        ],
    )]
    public function approve(Request $request, Loan $loan, LoanApprovalStep $approvalStep): JsonResponse
    {
        $this->authorize('loans:view');

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
            'forward_to_user_id' => ['nullable', 'integer', 'min:1'],
            'step_id' => ['nullable', 'integer', 'min:1'],
        ], self::STEP_ID_MESSAGES);

        $this->chain->approve(
            $loan,
            $approvalStep,
            $request->user(),
            $validated['remarks'] ?? null,
            isset($validated['forward_to_user_id']) ? (int) $validated['forward_to_user_id'] : null,
            isset($validated['step_id']) ? (int) $validated['step_id'] : null,
        );

        return response()->json([
            'message' => 'Approval step signed off.',
            'data' => $this->state($loan->refresh(), $request->user()),
        ]);
    }

    #[OA\Patch(
        path: '/api/loans/{loan}/approval-steps/{approvalStep}/send-back',
        summary: 'Send the loan back to an earlier step for revision',
        description: 'Freezes the current round as history and opens round N+1 with `target_step_order` pending. The loan stays in `for_review` — a send-back is a move within review, not a rejection.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'loan', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'approvalStep', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['target_step_order', 'remarks'],
                properties: [
                    new OA\Property(property: 'target_step_order', type: 'integer', minimum: 0, description: 'Must be earlier than the acting step and exist in the chain.'),
                    new OA\Property(property: 'remarks', type: 'string', maxLength: 2000, description: 'Required — the reason the loan is going back.'),
                    new OA\Property(property: 'step_id', type: 'integer', nullable: true, description: 'The step the screen showed as pending (`steps[].id`, the same row as the URL). When sent and that step isn\'t the one waiting any more, 409 in words: "That approval step isn\'t waiting any more: the loan is now at the \"{step}\" step. Reload it." Absent: no check (older screens).'),
                ],
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Loan sent back; a new round is open'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: "Requesting user does not hold the step's role"),
            new OA\Response(response: 404, description: 'Step does not belong to this loan'),
            new OA\Response(response: 409, description: 'Another decision on this loan (a step sign-off, a send-back, or a direct approve or reject) was saved at the same time, or the write deadlocked; nothing was written and nobody was notified. Message: "Another change to this loan was saved at the same time. Reload and try again." Also a sent `step_id` that isn\'t the step waiting any more, in words naming the step the loan is at now.'),
            new OA\Response(response: 422, description: 'Missing remarks, bad target, non-pending step, or loan not in for_review'),
        ],
    )]
    public function sendBack(Request $request, Loan $loan, LoanApprovalStep $approvalStep): JsonResponse
    {
        $this->authorize('loans:view');

        // `remarks` is REQUIRED here and optional on approve: a send-back is
        // the only action that asks somebody else to redo work, and the whole
        // point of the round it opens is to say why.
        $validated = $request->validate([
            'target_step_order' => ['required', 'integer', 'min:0'],
            'remarks' => ['required', 'string', 'max:2000'],
            'step_id' => ['nullable', 'integer', 'min:1'],
        ], self::STEP_ID_MESSAGES);

        $this->chain->sendBack(
            $loan,
            $approvalStep,
            (int) $validated['target_step_order'],
            $request->user(),
            $validated['remarks'],
            isset($validated['step_id']) ? (int) $validated['step_id'] : null,
        );

        return response()->json([
            'message' => 'Loan sent back for revision.',
            'data' => $this->state($loan->refresh(), $request->user()),
        ]);
    }

    #[OA\Get(
        path: '/api/loans/{loan}/approval/forward-candidates',
        summary: 'Who the next approval step can be forwarded to',
        description: 'For a draft, the step its submit would make pending (from the configured chain); in review, the step after the pending one. The caller must be able to submit the draft, or to act on the pending step. `users` are the users that step can be forwarded to (the rule `forward_to_user_id` is checked by), by name, as `{id, name}` only. `next_step` is null, and `users` empty, when the pending step is the last.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'loan', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The next step and its candidates',
                content: new OA\JsonContent(properties: [
                    new OA\Property(property: 'data', type: 'object', properties: [
                        new OA\Property(property: 'next_step', type: 'object', nullable: true, properties: [
                            new OA\Property(property: 'name', type: 'string', example: 'Manager'),
                            new OA\Property(property: 'role', type: 'string', example: 'manager'),
                            new OA\Property(property: 'role_label', type: 'string', example: 'Manager'),
                            new OA\Property(property: 'kind', type: 'string', enum: ['submit', 'approve', 'release']),
                        ]),
                        new OA\Property(property: 'users', type: 'array', items: new OA\Items(properties: [
                            new OA\Property(property: 'id', type: 'integer'),
                            new OA\Property(property: 'name', type: 'string'),
                        ], type: 'object')),
                    ]),
                ]),
            ),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'The caller can\'t submit the draft or act on the pending step'),
            new OA\Response(response: 404, description: 'No such loan, or outside the caller\'s branches'),
            new OA\Response(response: 422, description: 'The loan is neither a draft nor for approval'),
        ],
    )]
    public function forwardCandidates(Request $request, Loan $loan): JsonResponse
    {
        $this->authorize('loans:view');

        $user = $request->user();
        $target = $this->chain->forwardTarget($loan, $user);

        if ($target === null) {
            return response()->json(['data' => ['next_step' => null, 'users' => []]]);
        }

        $step = $target['step'];
        $role = Role::query()->where('name', $step->role)->get()->first(fn (Role $role) => $role->name === $step->role);

        return response()->json(['data' => [
            'next_step' => [
                'name' => $step->name,
                'role' => $step->role,
                'role_label' => $role?->auditLabel() ?? Role::fallbackLabel($step->role),
                'kind' => $step->kind,
            ],
            'users' => $this->chain->forwardCandidates($loan, $step, $target['last_approve'], $user)
                ->map(fn (User $candidate) => ['id' => (int) $candidate->id, 'name' => $candidate->full_name])
                ->values()
                ->all(),
        ]]);
    }

    /**
     * @return array{current_steps: list<array<string, mixed>>, rounds: list<array<string, mixed>>, left_out_steps: list<array<string, mixed>>}
     */
    private function state(Loan $loan, ?User $viewer): array
    {
        $steps = $loan->approvalSteps()->with(['actedByUser', 'assignee.roles', 'assignee.permissions'])->get();

        if ($steps->isEmpty()) {
            return ['current_steps' => [], 'rounds' => [], 'left_out_steps' => []];
        }

        $currentRound = (int) $steps->max('round');
        $byRound = $steps->groupBy('round');

        $rounds = $byRound
            ->filter(fn ($_, $round) => (int) $round < $currentRound)
            ->sortKeys()
            ->map(function ($roundSteps, $round) use ($loan, $viewer) {
                // A frozen round is closed by exactly one sent_back step — the
                // one whose actor asked for the revision. That row IS the
                // round's sent_back_by/at/remarks; the frontend's RevisionRound
                // reads them as three flat fields.
                $sentBack = $roundSteps->firstWhere('status', LoanApprovalStep::STATUS_SENT_BACK);

                return [
                    'round' => (int) $round,
                    'sent_back_by' => $sentBack?->actedByUser?->full_name,
                    'sent_back_at' => $sentBack?->acted_at?->toIso8601String(),
                    'sent_back_remarks' => $this->composeSentBackRemarks($sentBack, $roundSteps),
                    'steps' => $roundSteps->map(fn (LoanApprovalStep $s) => $this->presentStep($s, $loan, $viewer))->values()->all(),
                ];
            })
            ->values()
            ->all();

        $current = LoanApprovalStep::currentRound($steps);

        return [
            'current_steps' => $current
                ->map(fn (LoanApprovalStep $s) => $this->presentStep($s, $loan, $viewer))
                ->values()
                ->all(),
            'rounds' => $rounds,
            'left_out_steps' => $this->chain->leftOutSteps($loan, $current),
        ];
    }

    /**
     * The round summary line, render-ready.
     *
     * The frontend prints this string verbatim, so the target step's name has
     * to be in it — "To Loan Processor: Missing collateral docs" — otherwise
     * the summary never says where the loan went back to. Composed on read
     * rather than stored, so `loan_approval_steps.remarks` and the audit row
     * both keep the reviewer's own words with nothing prepended; the step row
     * in the UI renders that bare remark separately.
     *
     * @param  Collection<int, LoanApprovalStep>  $roundSteps
     */
    private function composeSentBackRemarks(?LoanApprovalStep $sentBack, $roundSteps): ?string
    {
        if ($sentBack === null) {
            return null;
        }

        $target = $sentBack->sent_back_to_step_order === null
            ? null
            : $roundSteps->firstWhere('step_order', $sentBack->sent_back_to_step_order);

        return $target === null
            ? $sentBack->remarks
            : "To {$target->name}: {$sentBack->remarks}";
    }

    /**
     * @return array<string, mixed>
     */
    private function presentStep(LoanApprovalStep $step, Loan $loan, ?User $viewer): array
    {
        return [
            // Not in the frontend's ApprovalStep interface, but the two PATCH
            // endpoints are addressed by it, so the client cannot act without it.
            'id' => $step->id,

            // `index` rather than `step_order`: the loan detail page has always
            // called this field index, and renaming it there is a frontend change.
            'index' => $step->step_order,
            'step_id' => $step->step_id,
            'name' => $step->name,
            // The label configured for this step, snapshotted at submit, so the
            // loan page reads it from the same row as the step name.
            'status_label' => $step->status_label,
            'role' => $step->role,
            'kind' => $step->kind,
            'status' => $step->status,
            'remarks' => $step->remarks,

            // ISO 8601 with the +08:00 offset rather than this codebase's usual
            // toDateTimeString(): the frontend annotates this field `// ISO` and
            // parses it with `new Date()`, which is only unambiguous with an offset.
            'acted_at' => $step->acted_at?->toIso8601String(),

            // A display NAME, not an id — the existing UI renders this string
            // directly. `acted_by_id` carries the id for anything that needs it.
            'acted_by' => $step->actedByUser?->full_name,
            'acted_by_id' => $step->acted_by,

            // Who the step was forwarded to, by name only, or null.
            'assigned_to' => $step->assignee === null
                ? null
                : ['id' => (int) $step->assignee->id, 'name' => $step->assignee->full_name],

            // The server's full answer, not just the client's role check: a step
            // is only actionable if the viewer holds the role AND the step is
            // pending AND the loan is in the status that step belongs to.
            'can_act' => $step->status === LoanApprovalStep::STATUS_PENDING
                && self::loanStatusAllowsActingOn($step, $loan)
                && $this->chain->canAct($step, $viewer),
        ];
    }

    /**
     * Which loan status each kind of step belongs to.
     *
     * The release step is the whole reason this is not a single `for_review`
     * check. Approving the LAST approve step takes the loan to `approved` and
     * leaves the release step pending — so a flat `for_review` test reports
     * `can_act: false` on it for everyone, admins included. The frontend gates
     * the Release action on this flag alone (`can_act ?? clientRoleCheck`, and
     * `false` is not nullish so it never falls back), which means the button
     * never renders and a chain can never be completed through the UI.
     */
    private static function loanStatusAllowsActingOn(LoanApprovalStep $step, Loan $loan): bool
    {
        return $step->kind === LoanApprovalStep::KIND_RELEASE
            ? $loan->status === 'approved'
            : $loan->status === 'for_review';
    }
}
