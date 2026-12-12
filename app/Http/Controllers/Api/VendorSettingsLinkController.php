<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MenuVisibility\AdministratorOverride;
use App\Services\VendorSettings\VendorSettingsLinks;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/**
 * Settings → Vendora Link → Settings Link (contract §6): the site's switch for
 * Vendora CRM's settings channel, its allow-list, its one `vs_` token, and the
 * latest changes made through it.
 *
 * Every route needs `vendor_settings:manage` (super_admin only). Changes also
 * need the administrator override open on this sign-in. While
 * VENDOR_SETTINGS_ENABLED is off every route answers 404
 * (EnsureVendorSettingsEnabled).
 */
class VendorSettingsLinkController extends Controller
{
    public const PERMISSION = 'vendor_settings:manage';

    public const NO_ACCESS = "You don't have access to the Vendora Settings Link: it needs the permission to manage it.";

    public const OVERRIDE_REQUIRED = 'Enter the administrator password to change the Vendora Settings Link.';

    public const MAX_ALLOWED_IPS = 20;

    public function __construct(
        private readonly VendorSettingsLinks $links,
        private readonly AdministratorOverride $override,
    ) {}

    #[OA\Get(
        path: '/api/settings/vendor-settings',
        summary: 'The Vendora Settings Link',
        description: 'Needs vendor_settings:manage. {enabled, allowed_ips, token: null|{hint, created_at, created_by: {name}, last_used_at}, recent_changes: [{at, description}]} (the 10 latest changes made through Vendora CRM). The token itself is never returned here.',
        tags: ['Vendora Settings Link'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The Settings Link'),
            new OA\Response(response: 403, description: 'No permission, in words'),
        ],
    )]
    public function show(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        return response()->json($this->links->present());
    }

    #[OA\Put(
        path: '/api/settings/vendor-settings',
        summary: 'Turn the Settings Link on or off, or set its allowed addresses',
        description: 'Needs vendor_settings:manage and an open administrator override (403 `override_required`). Only the fields sent change. `allowed_ips`: up to 20 IPv4 or IPv6 addresses or CIDR ranges; empty lets any address in. Audited when something changes.',
        tags: ['Vendora Settings Link'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'enabled', type: 'boolean'),
            new OA\Property(property: 'allowed_ips', type: 'array', items: new OA\Items(type: 'string'), example: ['203.0.113.10', '198.51.100.0/24']),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'The GET body'),
            new OA\Response(response: 403, description: 'No permission, or `code: override_required`'),
            new OA\Response(response: 422, description: 'A field that isn\'t valid, in words'),
        ],
    )]
    public function update(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $validated = Validator::make($request->all(), [
            'enabled' => ['sometimes', 'boolean'],
            'allowed_ips' => ['sometimes', 'present', 'array', 'max:'.self::MAX_ALLOWED_IPS],
            'allowed_ips.*' => ['bail', 'string', 'max:64', 'distinct', $this->addressRule()],
        ], [
            'enabled.boolean' => 'Send the settings link switch as on or off (true or false).',
            'allowed_ips.present' => 'Send the allowed addresses as a list.',
            'allowed_ips.array' => 'Send the allowed addresses as a list.',
            'allowed_ips.max' => 'List at most 20 allowed addresses.',
            'allowed_ips.*.string' => 'Each allowed address is an IPv4 or IPv6 address, or a range such as 203.0.113.0/24.',
            'allowed_ips.*.max' => 'Each allowed address is an IPv4 or IPv6 address, or a range such as 203.0.113.0/24.',
            'allowed_ips.*.distinct' => 'That address is listed twice.',
        ])->validate();

        if (array_key_exists('allowed_ips', $validated)) {
            $validated['allowed_ips'] = array_values(array_map(fn (string $ip): string => strtolower(trim($ip)), $validated['allowed_ips']));
        }

        $this->links->update($validated, $request->user());

        return response()->json($this->links->present());
    }

    #[OA\Post(
        path: '/api/settings/vendor-settings/token',
        summary: 'Issue the settings token',
        description: 'Needs vendor_settings:manage and an open administrator override. Issues a new `vs_` token and revokes any active one in the same step. The token is in this answer only (sent no-store); the server keeps its SHA-256. Audited.',
        tags: ['Vendora Settings Link'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 201, description: '{token, hint}'),
            new OA\Response(response: 403, description: 'No permission, or `code: override_required`'),
        ],
    )]
    public function issueToken(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        // The token is in this answer only: no cache may keep it.
        return response()->json($this->links->issueToken($request->user()), 201)
            ->header('Cache-Control', 'no-store, private');
    }

    #[OA\Delete(
        path: '/api/settings/vendor-settings/token',
        summary: 'Revoke the settings token',
        description: 'Needs vendor_settings:manage and an open administrator override. The channel refuses the token at once. Audited when a token was active.',
        tags: ['Vendora Settings Link'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 204, description: 'Revoked'),
            new OA\Response(response: 403, description: 'No permission, or `code: override_required`'),
        ],
    )]
    public function revokeToken(Request $request): Response
    {
        $this->authorizeWrite($request);

        $this->links->revokeToken($request->user());

        return response()->noContent();
    }

    /** @throws AuthorizationException */
    private function authorizeManage(Request $request): void
    {
        if (! $request->user()?->can(self::PERMISSION)) {
            throw new AuthorizationException(self::NO_ACCESS);
        }
    }

    /** The permission, then an administrator override open on this sign-in's token. */
    private function authorizeWrite(Request $request): void
    {
        $this->authorizeManage($request);

        if ($this->override->expiresAt($request->user()->currentAccessToken()) === null) {
            throw new HttpResponseException(response()->json([
                'code' => 'override_required',
                'message' => self::OVERRIDE_REQUIRED,
            ], 403));
        }
    }

    /** An IPv4 or IPv6 address, or a CIDR range of one. */
    private function addressRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = is_string($value) ? trim($value) : '';
            [$address, $bits] = array_pad(explode('/', $value, 2), 2, null);
            $v4 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $v6 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            $bitsOk = $bits === null || (preg_match('/^\d{1,3}$/', $bits) === 1 && (int) $bits <= ($v4 ? 32 : 128));

            if ((! $v4 && ! $v6) || ! $bitsOk) {
                $fail('Each allowed address is an IPv4 or IPv6 address, or a range such as 203.0.113.0/24.');
            }
        };
    }
}
