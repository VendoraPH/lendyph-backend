<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillableEvent;
use App\Models\User;
use App\Services\Billing\UsageReport;
use App\Services\BranchAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/**
 * Settings → Usage (Existing Loans plan §4): the deployment's billable events
 * by month, and their export for Vendora's CRM. Both need `usage:view` and
 * `branches:view_all`: the usage ledger is the whole cooperative's.
 */
class UsageController extends Controller
{
    public const REFUSAL = 'The usage page needs the permission to view usage and access to every branch.';

    public function __construct(private readonly UsageReport $report) {}

    #[OA\Get(
        path: '/api/usage/events',
        summary: 'A month\'s billable events',
        description: 'The usage ledger for one billing month (Manila), oldest first, 50 a page (`per_page` up to 100). Each row: uuid, event_type (existing_loan_registration, loan_release) and its label, entry (charge, reversal) and its label, occurred_at (ISO 8601 with the Manila offset), billing_period, list_amount (2-decimal string; a reversal is negative), currency, reverses_uuid and loan_display_number. `meta.totals` lists every event type with charges, reversals, the net count and the net list amount; `meta.list_amount` is the month\'s net list amount. Needs usage:view and branches:view_all.',
        tags: ['Usage'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2026-12')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The paginator envelope `{data, links, meta}`'),
            new OA\Response(response: 403, description: 'Missing usage:view or branches:view_all, in words'),
            new OA\Response(response: 422, description: '`errors.month`: not YYYY-MM'),
        ],
    )]
    public function events(Request $request): JsonResponse
    {
        $this->authorizeUsage($request);
        $month = $this->month($request, withPaging: true);
        $perPage = min(max((int) ($request->query('per_page') ?? 50), 1), 100);

        $page = $this->report->page($month, $perPage);
        $totals = $this->report->totals($month);

        return response()->json([
            'data' => collect($page->items())->map(fn (BillableEvent $event): array => $this->report->row($event))->values(),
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
                'month' => $month,
                'month_label' => UsageReport::monthWords($month),
                'totals' => $totals['types'],
                'list_amount' => $totals['list_amount'],
            ],
        ]);
    }

    #[OA\Get(
        path: '/api/usage/export',
        summary: 'Export a month\'s billable events for the CRM',
        description: 'A CSV (`usage-YYYY-MM.csv`): uuid, event_type, entry, occurred_at, billing_period, list_amount, currency, reverses_uuid. Never the loan, its number, the member or the amount lent. The last line is `sha256,<hex>`, the SHA-256 of every byte before it, also sent as the `X-Checksum-SHA256` header. Each export writes an audit row. Needs usage:view and branches:view_all. Same file as `php artisan usage:export --month=YYYY-MM`.',
        tags: ['Usage'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2026-12')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'text/csv'),
            new OA\Response(response: 403, description: 'Missing usage:view or branches:view_all, in words'),
            new OA\Response(response: 422, description: '`errors.month`: not YYYY-MM'),
        ],
    )]
    public function export(Request $request): Response
    {
        $user = $this->authorizeUsage($request);
        $month = $this->month($request);

        $export = $this->report->export($month, $user->id);

        return response($export['csv'], 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="usage-'.$month.'.csv"',
            'X-Checksum-SHA256' => $export['checksum'],
            'Cache-Control' => 'no-store',
        ]);
    }

    private function authorizeUsage(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->can('usage:view') || ! $user->can(BranchAccess::VIEW_ALL)) {
            throw new AuthorizationException(self::REFUSAL);
        }

        return $user;
    }

    private function month(Request $request, bool $withPaging = false): string
    {
        $rules = ['month' => ['required', 'string', 'regex:'.UsageReport::MONTH_PATTERN]];
        $messages = [
            'month.required' => UsageReport::MONTH_REFUSAL,
            'month.string' => UsageReport::MONTH_REFUSAL,
            'month.regex' => UsageReport::MONTH_REFUSAL,
        ];

        if ($withPaging) {
            $rules['per_page'] = ['nullable', 'integer', 'min:1'];
            $rules['page'] = ['nullable', 'integer', 'min:1'];
            $messages['per_page.integer'] = 'Rows per page must be a whole number from 1 to 100.';
            $messages['per_page.min'] = 'Rows per page must be a whole number from 1 to 100.';
            $messages['page.integer'] = 'The page must be a whole number from 1.';
            $messages['page.min'] = 'The page must be a whole number from 1.';
        }

        return (string) Validator::make($request->query(), $rules, $messages)->validate()['month'];
    }
}
