<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Modules\FeatureSwitches;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * The runtime feature switches for the Lendy frontend (Vendora Settings Link,
 * contract §2): every editable feature, a backend one as its deploy ceiling
 * AND its switch, a frontend one as its switch. The browser ANDs each with its
 * build flag.
 */
class ModulesController extends Controller
{
    #[OA\Get(
        path: '/api/modules',
        summary: 'The runtime feature switches',
        description: 'Any signed-in staff user. {features: {linda_open_questions, amla_monitoring, receipt_share_links, fee_formulas, penalty_configs, td_cash_reference, cash_pledge_reference, multi_branch, binhs_amortization}}, each true or false.',
        tags: ['Vendora Settings Link'],
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: '{features: {key: bool}}')],
    )]
    public function __invoke(FeatureSwitches $switches): JsonResponse
    {
        return response()->json(['features' => $switches->forFrontend()]);
    }
}
