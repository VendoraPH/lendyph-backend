<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Borrower;
use App\Models\PortalUser;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Portal\EcommConsent;
use App\Services\Portal\PortalTerms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * A member's consent to electronic notices on the member page: staff record
 * what a member tells them at the branch, given or withdrawn, for any member,
 * portal or not. It belongs to the member, and the portal shows the member the
 * same value. The member binding is branch-scoped, so another branch's member
 * answers 404.
 */
class BorrowerEcommConsentController extends Controller
{
    public function __construct(
        private readonly EcommConsent $consent,
        private readonly PortalTerms $terms,
    ) {}

    #[OA\Get(
        path: '/api/borrowers/{borrower}/ecomm-consent',
        summary: 'A member\'s consent to electronic notices',
        description: 'Needs borrowers:view and the member\'s branch. {has_portal_account, ecomm_consent, consented_at, can_give, consent{version, body}} where `consent` is the published consent text (null while none is).',
        tags: ['Borrowers'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'borrower', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'The consent'), new OA\Response(response: 404, description: 'Not found')],
    )]
    public function show(Borrower $borrower): JsonResponse
    {
        $this->authorize('borrowers:view');

        return response()->json(['success' => true, 'data' => $this->state($borrower)]);
    }

    #[OA\Put(
        path: '/api/borrowers/{borrower}/ecomm-consent',
        summary: 'Record a member\'s consent to electronic notices, given or withdrawn, at the branch',
        description: 'Needs borrowers:update and the member\'s branch, for any member, portal or not. `consent` true records the member\'s consent to the published text, naming its `version` and `read_with_member: true` (the staff member read it with them): 422 unless current, while no text is published, or unless the member is active (checked again under the lock); false records its withdrawal, always. Audited on the member with the staff member and the channel (at the branch); a member who uses the portal is told there. Recording the choice already recorded writes nothing.',
        tags: ['Borrowers'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'borrower', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['consent'], properties: [
            new OA\Property(property: 'consent', type: 'boolean'),
            new OA\Property(property: 'version', type: 'string', description: 'Required with consent true'),
            new OA\Property(property: 'read_with_member', type: 'boolean', description: 'Required (true) with consent true'),
        ])),
        responses: [new OA\Response(response: 200, description: 'The consent'), new OA\Response(response: 404, description: 'Not found'), new OA\Response(response: 422, description: 'In words')],
    )]
    public function update(Request $request, Borrower $borrower): JsonResponse
    {
        $this->authorize('borrowers:update');
        $request->validate(['consent' => ['required', 'boolean']]);
        $give = $request->boolean('consent');
        $version = null;

        if ($give) {
            $refusal = $this->consent->refusal($borrower);

            if ($refusal !== null) {
                throw ValidationException::withMessages(['consent' => [$refusal]]);
            }

            $version = (string) $this->consent->version();
            $request->validate(
                ['version' => ['required', 'string', Rule::in([$version])], 'read_with_member' => ['accepted']],
                [
                    'version.required' => 'Read the current consent text with the member first.',
                    'version.in' => "Read the current consent text (version {$version}) with the member first.",
                    'read_with_member.accepted' => 'Confirm you read the consent text with the member and they agree.',
                ],
            );
        }

        $this->consent->change($borrower, $give, $version, EcommConsent::CHANNEL_BRANCH, $request->user(), extra: $give ? ['read_with_member' => true] : []);

        return response()->json([
            'success' => true,
            'message' => $give ? 'The member\'s consent is recorded.' : 'The member\'s withdrawal is recorded.',
            'data' => $this->state($borrower->refresh()),
        ]);
    }

    /** @return array<string, mixed> */
    private function state(Borrower $borrower): array
    {
        $version = $this->consent->version();

        return [
            // Whether the member also sees it in the portal: false while the
            // Member Portal is hidden in Menu Visibility.
            'has_portal_account' => ! in_array('member_portal', app(MenuVisibility::class)->hidden(), true)
                && PortalUser::query()->where('borrower_id', $borrower->getKey())->exists(),
            'ecomm_consent' => $borrower->acceptsElectronicNotices(),
            'consented_at' => $borrower->ecomm_consent_at,
            'can_give' => $this->consent->refusal($borrower) === null,
            'consent' => $version === null ? null : ['version' => $version, 'body' => $this->terms->current()?->consent_body],
        ];
    }
}
