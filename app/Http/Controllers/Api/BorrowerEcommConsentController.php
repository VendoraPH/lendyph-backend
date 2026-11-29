<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Borrower;
use App\Models\PortalUser;
use App\Services\Portal\EcommConsent;
use App\Services\Portal\PortalTerms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * A member's consent to electronic notices on the member page: staff record
 * what a member tells them at the branch, given or withdrawn. It is kept with
 * the member's portal account, which the portal shows the member. The member
 * binding is branch-scoped, so another branch's member answers 404.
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
        description: 'Needs borrowers:update and the member\'s branch. `consent` true records the member\'s consent to the published text, naming its `version` (422 unless current, while no text is published, or for a former member or a portal account turned off); false records its withdrawal, always. 422 when the member has no portal account. Audited with the staff member and the channel (at the branch); the member is told in the portal. Recording the choice already recorded writes nothing.',
        tags: ['Borrowers'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'borrower', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['consent'], properties: [
            new OA\Property(property: 'consent', type: 'boolean'),
            new OA\Property(property: 'version', type: 'string', description: 'Required with consent true'),
        ])),
        responses: [new OA\Response(response: 200, description: 'The consent'), new OA\Response(response: 404, description: 'Not found'), new OA\Response(response: 422, description: 'In words')],
    )]
    public function update(Request $request, Borrower $borrower): JsonResponse
    {
        $this->authorize('borrowers:update');
        $request->validate(['consent' => ['required', 'boolean']]);
        $give = $request->boolean('consent');
        $portalUser = PortalUser::query()->where('borrower_id', $borrower->getKey())->first();

        if ($portalUser === null) {
            throw ValidationException::withMessages(['consent' => ['This member has no Member Portal account yet, which is where the consent is kept. Invite them to the portal first.']]);
        }

        $version = null;

        if ($give) {
            $refusal = match (true) {
                ! $this->consent->hasText() => 'There is no consent text to agree to yet. Publish one in Settings → Member Portal first.',
                in_array($borrower->status, Borrower::FORMER_MEMBER_STATUSES, true) => 'A former member can\'t give consent.',
                $portalUser->status === PortalUser::STATUS_DISABLED => 'This member\'s portal access is turned off, so a consent can\'t be recorded.',
                default => null,
            };

            if ($refusal !== null) {
                throw ValidationException::withMessages(['consent' => [$refusal]]);
            }

            $version = (string) $this->terms->current()?->version;
            $request->validate(
                ['version' => ['required', 'string', Rule::in([$version])]],
                ['version.required' => 'Read the current consent text with the member first.', 'version.in' => "Read the current consent text (version {$version}) with the member first."],
            );
        }

        $this->consent->change($portalUser, $give, $version, EcommConsent::CHANNEL_BRANCH, $request->user());

        return response()->json([
            'success' => true,
            'message' => $give ? 'The member\'s consent is recorded.' : 'The member\'s withdrawal is recorded.',
            'data' => $this->state($borrower),
        ]);
    }

    /** @return array<string, mixed> */
    private function state(Borrower $borrower): array
    {
        $portalUser = PortalUser::query()->where('borrower_id', $borrower->getKey())->first();
        $current = $this->terms->current();
        $text = $this->consent->hasText() ? ['version' => $current->version, 'body' => $current->consent_body] : null;

        return [
            'has_portal_account' => $portalUser !== null,
            'ecomm_consent' => $portalUser?->acceptsElectronicNotices() ?? false,
            'consented_at' => $portalUser?->ecomm_consent_at,
            'can_give' => $portalUser !== null
                && $text !== null
                && ! in_array($borrower->status, Borrower::FORMER_MEMBER_STATUSES, true)
                && $portalUser->status !== PortalUser::STATUS_DISABLED,
            'consent' => $text,
        ];
    }
}
