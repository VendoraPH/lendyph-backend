<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Models\Loan;
use App\Services\ExistingLoans\ExistingLoanEntry;
use App\Services\ExistingLoans\ExistingLoanNumbers;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Savings\IdempotentWrite;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * The Add Existing Loan quick entry: an existing loan typed in from the coop's
 * own records, one at a time, written by the Data Import's engine. Needs
 * `imports:process` and `loans:create` (ExistingLoanRequest), and both routes
 * answer 404 while Menu Visibility hides Data Import.
 */
class ExistingLoanController extends Controller
{
    public const NEXT_NUMBER_REFUSAL = 'Seeing the next loan number needs the permission to register existing loans, or both the Data Import permission and the permission to create loans.';

    private const BODY_DESCRIPTION = 'An existing loan: `borrower_id`, `loan_product_id`, optional `external_loan_no` (the previous loan no. in the coop\'s records; the loan\'s own number is the server\'s next EXST- number, and a sent `loan_account_number` is ignored), `purpose`, `principal_amount`, `interest_rate` (per month for monthly and upon-maturity loans, otherwise per instalment period), `payment_frequency`, `term_in_months`, `date_released`, optional `maturity_date` and `interest_amount` (filled in from the terms by the release engine when blank), optional `processing_fee`, `service_fee`, `other_fee_detail` and `other_fee_amount`, then `as_of_date`, `principal_balance` and `interest_balance`, and `confirm_duplicate` (true to save beside a likely duplicate). Money is pesos with at most two decimals; dates are YYYY-MM-DD.';

    #[OA\Post(
        path: '/api/existing-loans/preview',
        summary: 'Preview an existing loan',
        description: 'Validates the entry and rebuilds its schedule from the balances, as POST /api/existing-loans would save it. Writes nothing. Money is a two-decimal string; `warnings` lists what the save would note, in words, each with the `field` it concerns; `possible_duplicate` is `{code, display_number, message}` when the save would ask to confirm a likely duplicate, else null.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, description: self::BODY_DESCRIPTION, content: new OA\JsonContent(type: 'object')),
        responses: [
            new OA\Response(response: 200, description: 'The filled-in terms, totals, deductions, schedule and warnings'),
            new OA\Response(response: 403, description: 'Missing imports:process or loans:create, in words'),
            new OA\Response(response: 404, description: 'A member the caller can\'t see, or Data Import is hidden'),
            new OA\Response(response: 422, description: 'In words, keyed by the request\'s field names'),
        ],
    )]
    public function preview(ExistingLoanRequest $request, ExistingLoanEntry $entry): JsonResponse
    {
        return response()->json(['data' => $entry->preview($request->validated(), $request->user())]);
    }

    #[OA\Post(
        path: '/api/existing-loans',
        summary: 'Add an existing loan',
        description: 'An optional `Idempotency-Key` header (a UUID, one per submit) makes a resend safe, as on POST /api/loans: the same key with the same body creates nothing and answers 201 again with `Idempotent-Replayed: true`; the same key with another body is a 422 on `idempotency_key`, as is a key that is not a UUID; a refused save keeps no key. Without the header, nothing changes. The same member already holding an existing or imported loan released on the same date for the same amount answers 422 with `code` = possible_duplicate, `errors.possible_duplicate` and `duplicate_of.display_number`, unless the body carries `confirm_duplicate: true` (Save anyway, noted in the audit row). Saves the loan as Ongoing at once, with its schedule rebuilt from the balances and `imported_arrears_baseline` = `as_of_date`, so no penalty is charged before that date and no payment dated on or before it is accepted. No approval chain, no repayments, no journals and no notifications; one `existing_loan_added` audit row.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, description: self::BODY_DESCRIPTION, content: new OA\JsonContent(type: 'object')),
        responses: [
            new OA\Response(response: 201, description: '`{message, data: {id, display_number, loan_account_number}}`: the loan\'s EXST- number, given when the save commits'),
            new OA\Response(response: 403, description: 'Missing imports:process or loans:create, in words'),
            new OA\Response(response: 404, description: 'A member the caller can\'t see, or Data Import is hidden'),
            new OA\Response(response: 409, description: 'Another save with the same previous loan no., or another existing loan or change to the member or branch, at the same moment; nothing was saved'),
            new OA\Response(response: 422, description: 'In words, keyed by the request\'s field names; `code` = possible_duplicate for a likely duplicate; on `idempotency_key`, a bad or reused key'),
        ],
    )]
    public function store(ExistingLoanRequest $request, ExistingLoanEntry $entry, IdempotentWrite $idempotent): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        if (! $request->hasHeader(IdempotentWrite::HEADER)) {
            return $this->added($entry->store($validated, $user));
        }

        // With an Idempotency-Key (review M1a), as POST /loans takes one: a
        // resend gets the stored reply first, so it never waits on the
        // member's lock or is refused by a check the first save passed. Then,
        // holding the locks, IdempotentWrite saves the key and the loan in one
        // transaction. The key keeps only the loan's id.
        $answer = $idempotent->replayed($request) ?? $entry->storeWithin($validated, $user, fn (Closure $write): JsonResponse => $idempotent->run(
            $request,
            fn (): JsonResponse => response()->json(['loan_id' => $write()->getKey()], 201),
            ExistingLoanEntry::BUSY,
        ));
        $loanId = (int) $answer->getData(true)['loan_id'];

        if ($answer->headers->get(IdempotentWrite::REPLAY_HEADER) !== 'true') {
            return $this->added(Loan::query()->findOrFail($loanId));
        }

        // A resend shows the loan only while the caller can still see it.
        return $this->added(Loan::query()->visibleTo($user)->findOrFail($loanId))
            ->header(IdempotentWrite::REPLAY_HEADER, 'true');
    }

    /** The 201: `{message, data: {id, display_number, loan_account_number}}`. */
    private function added(Loan $loan): JsonResponse
    {
        $display = $loan->displayNumber();

        return response()->json([
            'message' => "Loan {$display} added.",
            'data' => ['id' => $loan->id, 'display_number' => $display, 'loan_account_number' => $loan->loan_account_number],
        ], 201);
    }

    #[OA\Get(
        path: '/api/existing-loans/next-number',
        summary: 'The next existing loan number',
        description: 'The EXST- number the next existing loan registered on this site would get (CRM task LLMP-1, D4), for the form\'s read-only Loan No. Reads only and reserves nothing: if another registration saves first, the saved loan gets the next free number, which the save answers with. Needs what one of the two registration forms needs (D8): `existing_loans:create` for the Existing Loans wizard, or `imports:process` and `loans:create` for the Add Existing Loan quick entry. A form that is switched off (the wizard\'s EXISTING_LOANS_ENABLED) or hidden in Menu Visibility (Existing Loans, Data Import) doesn\'t count; with both off it answers 404.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '`{"next": "EXST-00012"}`'),
            new OA\Response(response: 403, description: 'Neither registration form\'s permissions, in words'),
            new OA\Response(response: 404, description: 'Both registration forms are switched off or hidden'),
        ],
    )]
    public function nextNumber(Request $request, ExistingLoanNumbers $numbers, MenuVisibility $visibility): JsonResponse
    {
        $user = $request->user();
        $hidden = $visibility->hidden();
        $wizardOn = config('existing_loans.enabled') === true && ! in_array('loans.existing_loans', $hidden, true);
        $quickEntryOn = ! in_array('data_import', $hidden, true);

        if (! $wizardOn && ! $quickEntryOn) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $allowed = ($wizardOn && $user->can('existing_loans:create'))
            || ($quickEntryOn && $user->can('imports:process') && $user->can('loans:create'));

        if (! $allowed) {
            throw new AuthorizationException(self::NEXT_NUMBER_REFUSAL);
        }

        return response()->json(['next' => $numbers->next()]);
    }
}
