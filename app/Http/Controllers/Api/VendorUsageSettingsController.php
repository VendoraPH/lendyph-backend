<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\VendorUsageSetting;
use App\Services\Billing\UsageReport;
use App\Services\MenuVisibility\AdministratorOverride;
use App\Services\VendorUsage\VendorUsageAudit;
use App\Services\VendorUsage\VendorUsageCsv;
use App\Services\VendorUsage\VendorUsageFeed;
use App\Services\VendorUsage\VendorUsageKeys;
use App\Services\VendorUsage\VendorUsageSettings;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * Settings → Vendora Billing Link (CRM sales wave S4, contract B): the site's
 * feed and amount-sharing switches, its allow-list, its usage token, the pull
 * log, the billed events with the site's own loan numbers, and the signed
 * monthly CSV.
 *
 * Every route needs `vendor_usage:manage` (super_admin only) and
 * `branches:view_all`. Changes also
 * need the Menu Visibility administrator override open on this sign-in.
 * While VENDOR_USAGE_ENABLED is off every route answers 404
 * (EnsureVendorUsageEnabled).
 */
class VendorUsageSettingsController extends Controller
{
    public const PERMISSION = 'vendor_usage:manage';

    /** The billed events cover the whole cooperative, every branch's loans included. */
    public const ALL_BRANCHES = 'branches:view_all';

    public const NO_ACCESS = "You don't have access to the Vendora Billing Link: it needs the permission to manage it and access to every branch.";

    public const OVERRIDE_REQUIRED = 'Enter the administrator password to change the Vendora Billing Link.';

    public const MAX_ALLOWED_IPS = 20;

    public function __construct(
        private readonly VendorUsageSettings $settings,
        private readonly VendorUsageFeed $feed,
        private readonly AdministratorOverride $override,
    ) {}

    #[OA\Get(
        path: '/api/settings/vendor-usage',
        summary: 'The Vendora Billing Link settings',
        description: 'Needs vendor_usage:manage and branches:view_all. {data: {enabled, amounts_shared, allowed_ips, token: {active, prefix, issued_at, issued_by, last_used_at}|null, public_key_fingerprint, feed_url, override_open, override_expires_at, first_event_at}}. The token itself is never returned here.',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '{data: Settings}'),
            new OA\Response(response: 403, description: 'No permission, in words'),
        ],
    )]
    public function show(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        return self::wrapped($this->present($request));
    }

    #[OA\Patch(
        path: '/api/settings/vendor-usage',
        summary: 'Change the feed and amount-sharing switches or the allow-list',
        description: 'Needs vendor_usage:manage, branches:view_all and an open administrator override (403 `override_required`). Only the fields sent change. `allowed_ips`: up to 20 IPv4 or IPv6 addresses or CIDR ranges; empty lets any address read. The first switch-on makes the site\'s reference and signing keys. One audit row per save that changes something.',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'enabled', type: 'boolean'),
            new OA\Property(property: 'amounts_shared', type: 'boolean'),
            new OA\Property(property: 'allowed_ips', type: 'array', items: new OA\Items(type: 'string'), example: ['203.0.113.10', '198.51.100.0/24']),
        ])),
        responses: [
            new OA\Response(response: 200, description: '{data: Settings}'),
            new OA\Response(response: 403, description: 'No permission, or `code: override_required`'),
            new OA\Response(response: 422, description: 'A field that isn\'t valid, in words'),
        ],
    )]
    public function update(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $validated = Validator::make($request->all(), [
            'enabled' => ['sometimes', 'boolean'],
            'amounts_shared' => ['sometimes', 'boolean'],
            'allowed_ips' => ['sometimes', 'present', 'array', 'max:'.self::MAX_ALLOWED_IPS],
            'allowed_ips.*' => ['bail', 'string', 'max:64', 'distinct', $this->addressRule()],
        ], [
            'enabled.boolean' => 'Send the feed switch as on or off (true or false).',
            'amounts_shared.boolean' => 'Send the amount-sharing switch as on or off (true or false).',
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

        $this->settings->update($validated, $request->user());

        return self::wrapped($this->present($request));
    }

    #[OA\Post(
        path: '/api/settings/vendor-usage/token',
        summary: 'Issue the usage token',
        description: 'Needs vendor_usage:manage, branches:view_all and an open administrator override. Issues a new `vu_` token and revokes any active one in the same step. The token is in this answer only (sent no-store); the server keeps its SHA-256. The first token makes the site\'s keys if the feed never did. Audited.',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '{data: {token, settings}}'),
            new OA\Response(response: 403, description: 'No permission, or `code: override_required`'),
        ],
    )]
    public function issueToken(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $token = $this->settings->issueToken($request->user());

        // The token is in this answer only: no cache may keep it.
        return self::wrapped(['token' => $token, 'settings' => $this->present($request)])
            ->header('Cache-Control', 'no-store, private');
    }

    #[OA\Delete(
        path: '/api/settings/vendor-usage/token',
        summary: 'Revoke the usage token',
        description: 'Needs vendor_usage:manage, branches:view_all and an open administrator override. The feed refuses the token at once. 409 when no token is active. Audited.',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: '{data: Settings}'),
            new OA\Response(response: 403, description: 'No permission, or `code: override_required`'),
            new OA\Response(response: 409, description: 'No active token, in words'),
        ],
    )]
    public function revokeToken(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $this->settings->revokeToken($request->user());

        return self::wrapped($this->present($request));
    }

    #[OA\Get(
        path: '/api/settings/vendor-usage/pulls',
        summary: 'The pull log',
        description: 'Needs vendor_usage:manage and branches:view_all. Every feed read, newest first, from the audit trail: {id, at, endpoint (events, daily-totals, key), count, window_from, window_to, description}. `per_page` up to 100 (25).',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        responses: [new OA\Response(response: 200, description: 'The paginator envelope `{data, links, meta}`')],
    )]
    public function pulls(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $page = AuditLog::query()
            ->where('action', VendorUsageAudit::READ)
            ->where('auditable_type', VendorUsageSetting::class)
            ->orderByDesc('id')
            ->paginate(self::perPage($request, 25));

        return response()->json(self::envelope($page, function (AuditLog $log): array {
            $values = (array) ($log->new_values ?? []);

            return [
                'id' => $log->id,
                'at' => $log->created_at?->toJSON(),
                'endpoint' => $values['endpoint'] ?? null,
                'count' => isset($values['count']) ? (int) $values['count'] : null,
                'window_from' => $values['window_from'] ?? null,
                'window_to' => $values['window_to'] ?? null,
                'description' => $log->description,
            ];
        }));
    }

    #[OA\Get(
        path: '/api/settings/vendor-usage/billed-events',
        summary: 'A month\'s billed events, with this site\'s loan numbers',
        description: 'Needs vendor_usage:manage and branches:view_all. The events the feed sends for one billing month (Manila), oldest first, each with its loan and the loan\'s number on this site, so a CRM statement line can be checked by its `ref`: {id, occurred_at, kind, entry, loan_id, loan_display_number, ref, principal}. `ref` is null until the site\'s keys exist. `meta.counts` lists every kind with its charges and reversals. `per_page` up to 100 (50).',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2026-12'))],
        responses: [
            new OA\Response(response: 200, description: 'The paginator envelope with `meta.counts`'),
            new OA\Response(response: 422, description: '`errors.month`: not YYYY-MM'),
        ],
    )]
    public function billedEvents(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $month = self::month($request);

        $setting = VendorUsageSetting::current();
        $hasKeys = $setting->hasKeys();
        $page = $this->feed->month($month)->paginate(self::perPage($request, 50));

        $body = self::envelope($page, fn (BillableEvent $event): array => [
            'id' => $event->id,
            'occurred_at' => VendorUsageFeed::moment($event),
            'kind' => VendorUsageFeed::kind($event),
            'entry' => $event->entry,
            'loan_id' => (int) $event->loan_id,
            'loan_display_number' => VendorUsageFeed::displayNumber($event),
            'ref' => $hasKeys ? VendorUsageKeys::refOf($setting, $event) : null,
            'principal' => VendorUsageFeed::principal($event),
        ]);

        $body['meta']['month'] = $month;
        $body['meta']['counts'] = $this->feed->monthCounts($month);

        return response()->json($body);
    }

    #[OA\Get(
        path: '/api/settings/vendor-usage/export',
        summary: 'Download a month\'s signed usage CSV',
        description: 'Needs vendor_usage:manage and branches:view_all. Only a month that has ended in Manila (422 on `month` otherwise, in words). `vendora-usage-<host>-<YYYY-MM>.csv`: `ref,kind,entry,occurred_at,principal` (principal only while amounts are shared), one row per event of the month, then `#signature,ed25519,<host>,<YYYY-MM>,<fingerprint>,<base64 signature>`. The Ed25519 signature covers `vendora-usage-csv:v1\\n<host>\\n<YYYY-MM>\\n<fingerprint>\\n` followed by every byte before the signature line (its final newline included). 409 until the site\'s keys exist. Audited.',
        tags: ['Vendora Billing Link'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2026-12'))],
        responses: [
            new OA\Response(response: 200, description: 'text/csv'),
            new OA\Response(response: 409, description: 'No signing key yet, in words'),
            new OA\Response(response: 422, description: '`errors.month`: not YYYY-MM, or a month that hasn\'t ended'),
        ],
    )]
    public function export(Request $request, VendorUsageCsv $csv): Response
    {
        $this->authorizeManage($request);
        $month = self::month($request);

        $file = $csv->build($month, $request->user());

        return response($file['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Request $request): array
    {
        return $this->settings->present($request->user()?->currentAccessToken());
    }

    /** One object in the staff API's `{data: …}` wrapper, as Menu Visibility and Branding answer. */
    private static function wrapped(array $data): JsonResponse
    {
        return response()->json(['data' => $data]);
    }

    /**
     * `vendor_usage:manage` and `branches:view_all`: the billed events show
     * every branch's loan numbers and principals (security review of #456).
     *
     * @throws AuthorizationException
     */
    private function authorizeManage(Request $request): void
    {
        $user = $request->user();

        if (! $user?->can(self::PERMISSION) || ! $user->can(self::ALL_BRANCHES)) {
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

    private static function month(Request $request): string
    {
        $month = $request->query('month');

        if (! UsageReport::isMonth($month)) {
            throw ValidationException::withMessages(['month' => UsageReport::MONTH_REFUSAL]);
        }

        return (string) $month;
    }

    private static function perPage(Request $request, int $default): int
    {
        return min(max((int) ($request->query('per_page') ?? $default), 1), 100);
    }

    /**
     * The paginator envelope `{data, links, meta}`.
     *
     * @return array{data: list<array<string, mixed>>, links: array<string, ?string>, meta: array<string, mixed>}
     */
    private static function envelope(LengthAwarePaginator $page, Closure $row): array
    {
        return [
            'data' => array_values(array_map($row, $page->items())),
            'links' => [
                'first' => $page->url(1),
                'last' => $page->url($page->lastPage()),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }
}
