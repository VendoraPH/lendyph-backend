<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MenuVisibility\MenuVisibility;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * Menu Visibility (finish run round 6, Kevin's task 14zfbg0e9jq): which
 * side-menu modules this deployment hides. Every signed-in staff user reads
 * the list; only Vendora CRM changes it, through the signed settings channel
 * (Vendora Settings Link, contract §8), so the site has no page, write route
 * or override for it.
 */
class MenuVisibilityController extends Controller
{
    public function __construct(
        private readonly MenuVisibility $visibility,
    ) {}

    #[OA\Get(
        path: '/api/menu-visibility/hidden',
        summary: 'The hidden modules',
        description: 'Any signed-in staff user. The modules this deployment hides, submenus of a hidden menu included, in the side menu\'s order.',
        tags: ['Menu Visibility'],
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: '{data: {hidden: string[]}}')],
    )]
    public function hidden(): JsonResponse
    {
        return response()->json(['data' => ['hidden' => $this->visibility->hidden()]]);
    }
}
