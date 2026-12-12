<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VendorSettings\EnsureVendorSettingsSigned;
use App\Services\VendorSettings\VendorSettingsCatalog;
use App\Services\VendorSettings\VendorSettingsChanges;
use App\Services\VendorSettings\VendorSettingsSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * The Vendora Settings Link's channel v1 (contract §2 and §8): Vendora CRM
 * reads this site's menus, features and settings pages, and changes the
 * editable ones, with requests signed by its own Ed25519 key. The switch
 * (404), the `vendor-settings` limiter (429) and the signature (401) run
 * first. Changes are made as the site's primary super admin.
 */
class VendorSettingsApiController extends Controller
{
    public const MAX_CHANGES = 200;

    public const KEY_MISSING = 'Send an Idempotency-Key header (1 to 64 printable characters) with every change, so a retry can never apply it twice.';

    public const NO_SUPER_ADMIN = 'This site has no active super admin to make the changes as. Ask the site to activate one.';

    /** No control or invisible format characters in a name or reason. */
    private const PLAIN_TEXT = 'not_regex:/[\p{Cc}\p{Cf}]/u';

    public function __construct(
        private readonly VendorSettingsCatalog $catalog,
        private readonly VendorSettingsChanges $changes,
    ) {}

    #[OA\Get(
        path: '/api/vendor-settings/v1/settings',
        summary: 'This site\'s settings, for Vendora CRM',
        description: 'Signed by Vendora CRM (X-Vendora-Key, X-Vendora-Timestamp, X-Vendora-Nonce, X-Vendora-Signature; contract §8). {site: {host, name, commit}, version, read_at, groups: [{key, label}], settings: [{key, group, label, parent, type, value, options, editable, locked_reason}]}: menus in Menu Visibility\'s order, then features, then the settings pages. `version` is the SHA-256 of every listed key and value. Secrets are never listed and no member data is returned. Audited (actor type vendor).',
        tags: ['Vendora Settings Link'],
        responses: [
            new OA\Response(response: 200, description: 'The settings'),
            new OA\Response(response: 401, description: 'The request isn\'t signed by Vendora CRM'),
            new OA\Response(response: 404, description: 'Not set up on this site (switch, CRM key or host missing)'),
            new OA\Response(response: 503, description: 'No shared cache to remember signed requests'),
            new OA\Response(response: 429, description: 'More than 30 requests a minute'),
        ],
    )]
    public function show(): JsonResponse
    {
        return response()->json($this->catalog->body());
    }

    #[OA\Patch(
        path: '/api/vendor-settings/v1/settings',
        summary: 'Change this site\'s settings from Vendora CRM',
        description: 'Signed by Vendora CRM, with an `Idempotency-Key` header (1 to 64 printable characters; kept per CRM key). Made as the site\'s primary super admin; each page form\'s own authorize() runs as that user. Body {version, changes: [{key, value}] (1 to 200), actor: {name, crm_user_id}, reason?}. All or nothing: every change is checked, then all are applied through the site\'s own services in one transaction, under Menu Visibility\'s save lock. A stale version answers 409 with the current one. An unknown key, a locked key, a value of the wrong type, a feature the deploy has off or a value the site\'s own page refuses answers 422 on `changes.N.key` or `changes.N.value`, in words. The same key and body replay the first answer (`Idempotent-Replayed: true`); the same key with another body is a 422 on `idempotency_key`. One `vendor_settings_changed` audit row names the CRM person.',
        tags: ['Vendora Settings Link'],
        parameters: [new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, schema: new OA\Schema(type: 'string', maxLength: 64))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['version', 'changes', 'actor'], properties: [
            new OA\Property(property: 'version', type: 'string'),
            new OA\Property(property: 'changes', type: 'array', items: new OA\Items(properties: [
                new OA\Property(property: 'key', type: 'string', example: 'menu.linda'),
                new OA\Property(property: 'value', example: false),
            ])),
            new OA\Property(property: 'actor', properties: [
                new OA\Property(property: 'name', type: 'string', example: 'Arvin Edubas'),
                new OA\Property(property: 'crm_user_id', type: 'integer', example: 4),
            ], type: 'object'),
            new OA\Property(property: 'reason', type: 'string', maxLength: 500, nullable: true),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Applied: the new GET body'),
            new OA\Response(response: 409, description: '{message, version}: changed on the site since that version was read'),
            new OA\Response(response: 422, description: 'A refused change or request, in words'),
        ],
    )]
    public function update(Request $request): JsonResponse
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || preg_match('/^[\x20-\x7E]{1,64}$/', $key) !== 1) {
            throw ValidationException::withMessages(['idempotency_key' => self::KEY_MISSING]);
        }

        $input = Validator::make($request->json()->all(), [
            'version' => ['required', 'string', 'max:64'],
            'changes' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_CHANGES],
            'changes.*' => ['array'],
            'changes.*.key' => ['required'],
            'changes.*.value' => ['present'],
            'actor' => ['required', 'array'],
            'actor.name' => ['required', 'string', 'max:120', self::PLAIN_TEXT],
            'actor.crm_user_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:500', self::PLAIN_TEXT],
        ], [
            'version.*' => 'Send the version you read from this site.',
            'changes.required' => 'Send at least one change.',
            'changes.array' => 'Send the changes as a list.',
            'changes.list' => 'Send the changes as a list.',
            'changes.min' => 'Send at least one change.',
            'changes.max' => 'Send at most 200 changes at a time.',
            'changes.*.array' => 'Each change is a key and a value.',
            'changes.*.key.required' => 'Each change names the setting it changes.',
            'changes.*.value.present' => 'Each change carries the new value.',
            'actor.required' => 'Name the Vendora CRM person making the change.',
            'actor.array' => 'Name the Vendora CRM person making the change.',
            'actor.name.*' => 'Name the Vendora CRM person making the change (plain text, up to 120 characters).',
            'actor.crm_user_id.integer' => 'The Vendora CRM user id is a whole number.',
            'reason.*' => 'The reason is plain text of up to 500 characters.',
        ])->validate();

        $by = VendorSettingsSite::actingUser();

        if ($by === null) {
            return response()->json(['message' => self::NO_SUPER_ADMIN], 503);
        }

        return $this->changes->apply($request, (string) $request->attributes->get(EnsureVendorSettingsSigned::KEY_ID), $by, $input, $key);
    }
}
