<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ValidIdService;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * What the public membership form asks of an applicant, read before sign-in:
 * whether a valid ID is optional on this site (LLMP-5, MCC only; Vendora CRM's
 * feature.member_valid_id_optional, off by default). Staff Add Member reads the
 * same switch from GET /api/modules.
 */
class RegistrationSettingsController extends Controller
{
    #[OA\Get(
        path: '/api/registration/settings',
        summary: 'The public registration form\'s rules',
        description: 'No sign-in. {data: {valid_id_optional}}: false (the default) means the form asks for at least one valid ID, and a registration with none on file can\'t be approved.',
        tags: ['Borrowers'],
        responses: [new OA\Response(response: 200, description: '{data: {valid_id_optional: bool}}')],
    )]
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => ['valid_id_optional' => ValidIdService::optionalForNewMembers()]]);
    }
}
