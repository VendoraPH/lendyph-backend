<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Modules\FeatureSwitches;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * The runtime feature switches for the Lendy frontend (Vendora Settings Link,
 * contract §2 and §9): every module-switch feature, a backend one as its
 * deploy ceiling AND its switch, a frontend one as its switch. The browser ANDs
 * each with its build flag. AMLA monitoring is the deploy's alone and the
 * billing features aren't the frontend's, so neither is listed.
 */
class ModulesController extends Controller
{
    #[OA\Get(
        path: '/api/modules',
        summary: 'The runtime feature switches',
        description: 'Any signed-in staff user. {features: {linda_open_questions, receipt_share_links, fee_formulas, penalty_configs, td_cash_reference, cash_pledge_reference, multi_branch, binhs_amortization, member_valid_id_optional, share_capital_import_journals, void_payment_password}}, each true or false. member_valid_id_optional has no build flag: Add Member reads it as is. share_capital_import_journals and void_payment_password are read by the server alone.',
        tags: ['Vendora Settings Link'],
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: '{features: {key: bool}}')],
    )]
    public function __invoke(FeatureSwitches $switches): JsonResponse
    {
        return response()->json(['features' => $switches->forFrontend()]);
    }
}
