<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Services\ExistingLoans\ExistingLoanEntry;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * The Add Existing Loan quick entry: an existing loan typed in from the coop's
 * own records, one at a time, written by the Data Import's engine. Needs
 * `imports:process` and `loans:create` (ExistingLoanRequest), and both routes
 * answer 404 while Menu Visibility hides Data Import.
 */
class ExistingLoanController extends Controller
{
    private const BODY_DESCRIPTION = 'An existing loan: `borrower_id`, `loan_product_id`, `external_loan_no` (the Loan No. in the coop\'s records), `purpose`, `principal_amount`, `interest_rate` (per month for monthly and upon-maturity loans, otherwise per instalment period), `payment_frequency`, `term_in_months`, `date_released`, optional `maturity_date` and `interest_amount` (filled in from the terms by the release engine when blank), optional `processing_fee`, `service_fee`, `other_fee_detail` and `other_fee_amount`, then `as_of_date`, `principal_balance` and `interest_balance`. Money is pesos with at most two decimals; dates are YYYY-MM-DD.';

    #[OA\Post(
        path: '/api/existing-loans/preview',
        summary: 'Preview an existing loan',
        description: 'Validates the entry and rebuilds its schedule from the balances, as POST /api/existing-loans would save it. Writes nothing. Money is a two-decimal string; `warnings` lists what the save would note, in words, each with the `field` it concerns.',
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
        description: 'Saves the loan as Ongoing at once, with its schedule rebuilt from the balances and `imported_arrears_baseline` = `as_of_date`, so no penalty is charged before that date and no payment dated on or before it is accepted. No approval chain, no repayments, no journals and no notifications; one `existing_loan_added` audit row.',
        tags: ['Loans'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, description: self::BODY_DESCRIPTION, content: new OA\JsonContent(type: 'object')),
        responses: [
            new OA\Response(response: 201, description: '`{message, data: {id, display_number}}`'),
            new OA\Response(response: 403, description: 'Missing imports:process or loans:create, in words'),
            new OA\Response(response: 404, description: 'A member the caller can\'t see, or Data Import is hidden'),
            new OA\Response(response: 409, description: 'Another save with the same Loan No., or another change to the member or branch, at the same moment; nothing was saved'),
            new OA\Response(response: 422, description: 'In words, keyed by the request\'s field names'),
        ],
    )]
    public function store(ExistingLoanRequest $request, ExistingLoanEntry $entry): JsonResponse
    {
        $loan = $entry->store($request->validated(), $request->user());
        $display = $loan->displayNumber();

        return response()->json([
            'message' => "Loan {$display} added.",
            'data' => ['id' => $loan->id, 'display_number' => $display],
        ], 201);
    }
}
