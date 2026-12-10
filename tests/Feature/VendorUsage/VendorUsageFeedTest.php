<?php

namespace Tests\Feature\VendorUsage;

use App\Http\Middleware\VendorUsage\EnsureVendorUsageFeedEnabled;
use App\Http\Middleware\VendorUsage\EnsureVendorUsageToken;
use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\PortalUser;
use App\Models\VendorUsageToken;
use App\Providers\VendorUsageServiceProvider;
use App\Services\AuditLogService;
use App\Services\CsvImport\CsvImportProcessor;
use App\Services\VendorUsage\VendorUsageSettings;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Traits\BuildsCsvImports;
use Tests\Traits\SetupLendyPH;

/**
 * The usage feed v1 (CRM sales wave S4, contract A): what each record holds
 * and nothing else, its kinds, reversals and references, paging and windows,
 * daily totals, both switches, the token's isolation from every other route,
 * the allow-list, the limiter, and one audit row per read.
 */
class VendorUsageFeedTest extends TestCase
{
    use BuildsCsvImports, SetupLendyPH, VendorUsageTestHelpers;

    private const EVENTS = '/api/vendor-usage/v1/events';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    public function test_each_event_has_exactly_the_allowed_keys_with_principal_only_while_shared(): void
    {
        $this->release('2026-12-10 09:00', '25000.00');
        $this->registration('2026-12-10 10:00', '12000.50');
        $token = $this->feedOn();

        $off = $this->feed(self::EVENTS, $token)->assertOk();
        $this->assertCount(2, $off->json('data'));
        foreach ($off->json('data') as $event) {
            $this->assertSame(['ref', 'kind', 'entry', 'occurred_at'], array_keys($event));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $event['ref']);
            $this->assertContains($event['kind'], ['new_release', 'restructure_release', 'existing_loan_registration']);
            $this->assertContains($event['entry'], ['charge', 'reversal']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+08:00$/', $event['occurred_at']);
        }
        $this->assertSame(['data', 'next_cursor', 'site', 'generated_at'], array_keys($off->json()));
        $this->assertSame(['host' => 'mcc.lendyph.com', 'amounts_shared' => false], $off->json('site'));
        $this->assertSame('2026-12-10T09:00:00+08:00', $off->json('data.0.occurred_at'));

        app(VendorUsageSettings::class)->update(['amounts_shared' => true], $this->superAdminUser());

        $on = $this->feed(self::EVENTS, $token)->assertOk();
        foreach ($on->json('data') as $event) {
            $this->assertSame(['ref', 'kind', 'entry', 'occurred_at', 'principal'], array_keys($event));
        }
        $this->assertSame('25000.00', $on->json('data.0.principal'));
        $this->assertSame('12000.50', $on->json('data.1.principal'));
        $this->assertTrue($on->json('site.amounts_shared'));
    }

    public function test_kinds_follow_the_ledger_and_a_reversal_carries_its_charges_ref(): void
    {
        $source = $this->release('2026-12-10 08:00');
        $restructure = $this->release('2026-12-10 09:00', '30000.00', $source->loan);
        $charge = $this->registration('2026-12-10 10:00');
        $reversal = $this->reversal($charge, '2026-12-10 11:00');
        $token = $this->feedOn();

        $data = $this->feed(self::EVENTS, $token)->assertOk()->json('data');

        $this->assertSame(
            [['new_release', 'charge'], ['restructure_release', 'charge'], ['existing_loan_registration', 'charge'], ['existing_loan_registration', 'reversal']],
            array_map(fn (array $e) => [$e['kind'], $e['entry']], $data),
        );
        $this->assertSame($this->ref($source), $data[0]['ref']);
        $this->assertSame($this->ref($restructure), $data[1]['ref']);
        $this->assertSame($data[2]['ref'], $data[3]['ref'], 'a reversal carries its charge\'s ref');
        $this->assertSame($this->ref($charge), $this->ref($reversal));
        $this->assertNotSame($data[0]['ref'], $data[2]['ref']);
        $this->assertNotSame(hash('sha256', (string) $source->loan_id), $data[0]['ref']);
    }

    public function test_cursor_pages_in_order_without_gaps_or_repeats(): void
    {
        // Three events in the same second, then two later.
        for ($i = 0; $i < 3; $i++) {
            $this->release('2026-12-10 09:00');
        }
        $this->release('2026-12-10 09:30');
        $this->release('2026-12-11 08:00');
        $token = $this->feedOn();
        $all = BillableEvent::query()->orderBy('occurred_at')->orderBy('id')->get()->map(fn (BillableEvent $e) => $this->ref($e))->all();

        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $this->feed(self::EVENTS.'?limit=2'.($cursor === null ? '' : '&cursor='.$cursor), $token)->assertOk();
            $seen = [...$seen, ...array_column($page->json('data'), 'ref')];
            $cursor = $page->json('next_cursor');
            $pages++;
        } while ($cursor !== null && $pages < 10);

        $this->assertSame(3, $pages);
        $this->assertSame($all, $seen);

        $this->feed(self::EVENTS.'?cursor=not-a-cursor!', $token)->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
        $this->feed(self::EVENTS.'?limit=501', $token)->assertUnprocessable()->assertJsonValidationErrors(['limit']);
    }

    public function test_since_is_inclusive_and_until_exclusive(): void
    {
        $this->release('2026-11-30 23:59:59');
        $first = $this->release('2026-12-01 00:00:00');
        $this->release('2026-12-15 12:00:00');
        $this->release('2027-01-01 00:00:00');
        $token = $this->feedOn();

        $data = $this->feed(self::EVENTS.'?since='.urlencode('2026-12-01T00:00:00+08:00').'&until='.urlencode('2027-01-01T00:00:00+08:00'), $token)
            ->assertOk()->json('data');

        $this->assertSame(['2026-12-01T00:00:00+08:00', '2026-12-15T12:00:00+08:00'], array_column($data, 'occurred_at'));
        $this->assertSame($this->ref($first), $data[0]['ref']);

        // The same instant in UTC, and a `+` that arrived as a space.
        $utc = $this->feed(self::EVENTS.'?since='.urlencode('2026-11-30T16:00:00+00:00'), $token)->assertOk()->json('data');
        $this->assertCount(3, $utc);
        $this->feed(self::EVENTS.'?since=2026-12-01T00:00:00+08:00', $token)->assertOk()->assertJsonCount(3, 'data');

        $this->feed(self::EVENTS.'?since=2026-12-01', $token)->assertUnprocessable()->assertJsonValidationErrors(['since']);
        $this->feed(self::EVENTS.'?since='.urlencode('2026-12-02T00:00:00+08:00').'&until='.urlencode('2026-12-01T00:00:00+08:00'), $token)
            ->assertUnprocessable()->assertJsonValidationErrors(['until']);
    }

    public function test_daily_totals_count_per_day_kind_and_entry(): void
    {
        $source = $this->release('2026-12-01 09:00');
        $this->release('2026-12-01 10:00');
        $this->release('2026-12-01 23:59:59', '1000.00', $source->loan);
        $charge = $this->registration('2026-12-02 00:00:00');
        $this->reversal($charge, '2026-12-02 08:00');
        $this->release('2026-12-03 09:00');
        $token = $this->feedOn();

        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-01&to=2026-12-02', $token)->assertOk()
            ->assertExactJson([
                'data' => [
                    ['date' => '2026-12-01', 'kind' => 'new_release', 'entry' => 'charge', 'count' => 2],
                    ['date' => '2026-12-01', 'kind' => 'restructure_release', 'entry' => 'charge', 'count' => 1],
                    ['date' => '2026-12-02', 'kind' => 'existing_loan_registration', 'entry' => 'charge', 'count' => 1],
                    ['date' => '2026-12-02', 'kind' => 'existing_loan_registration', 'entry' => 'reversal', 'count' => 1],
                ],
                'site' => ['host' => 'mcc.lendyph.com', 'amounts_shared' => false],
            ]);

        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-01&to=2027-03-02', $token)->assertOk();
        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-01&to=2027-03-03', $token)->assertUnprocessable()->assertJsonValidationErrors(['to']);
        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-02&to=2026-12-01', $token)->assertUnprocessable()->assertJsonValidationErrors(['to']);
        $this->feed('/api/vendor-usage/v1/daily-totals?from=20261201&to=2026-12-02', $token)->assertUnprocessable()->assertJsonValidationErrors(['from']);
    }

    public function test_the_key_endpoint_names_the_public_key_and_its_fingerprint(): void
    {
        $token = $this->feedOn();
        $setting = $this->setting();

        $response = $this->feed('/api/vendor-usage/v1/key', $token)->assertOk();

        $this->assertSame(['algorithm', 'public_key', 'fingerprint'], array_keys($response->json()));
        $this->assertSame('ed25519', $response->json('algorithm'));
        $this->assertSame(32, strlen((string) base64_decode($response->json('public_key'), true)));
        $this->assertSame(substr(hash('sha256', base64_decode($setting->signing_public_key, true)), 0, 16), $response->json('fingerprint'));
    }

    public function test_either_switch_off_answers_404_and_never_429(): void
    {
        $this->release('2026-12-10 09:00');
        $token = $this->feedOn();

        config(['vendor_usage.enabled' => false]);
        for ($i = 0; $i <= VendorUsageServiceProvider::READS_PER_MINUTE + 2; $i++) {
            $this->feed(self::EVENTS, $token)->assertNotFound();
        }
        $this->feed('/api/vendor-usage/v1/key', $token)->assertNotFound();

        config(['vendor_usage.enabled' => true]);
        app(VendorUsageSettings::class)->update(['enabled' => false], $this->superAdminUser());
        $this->feed(self::EVENTS, $token)->assertNotFound();
        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-01&to=2026-12-02', $token)->assertNotFound();

        $this->assertSame(0, AuditLog::query()->where('action', 'vendor_usage_read')->count());
    }

    public function test_a_missing_wrong_or_revoked_token_answers_401(): void
    {
        $token = $this->feedOn();
        $refusal = ['message' => 'The usage token is missing, revoked or wrong.'];

        $this->feed(self::EVENTS, null)->assertUnauthorized()->assertExactJson($refusal);
        $this->feed(self::EVENTS, 'vu_'.str_repeat('A', 43))->assertUnauthorized()->assertExactJson($refusal);
        $this->feed(self::EVENTS, substr($token, 3))->assertUnauthorized();
        $this->feed(self::EVENTS, $token)->assertOk();

        app(VendorUsageSettings::class)->revokeToken($this->superAdminUser());

        $this->feed(self::EVENTS, $token)->assertUnauthorized()->assertExactJson($refusal);
        $this->feed('/api/vendor-usage/v1/key', $token)->assertUnauthorized();
    }

    public function test_staff_and_member_tokens_open_nothing_on_the_feed(): void
    {
        $this->feedOn();
        $staff = $this->admin->createToken('auth-token', ['*'], now()->addMinutes(30))->plainTextToken;
        $member = PortalUser::factory()->create()->createToken('Test device', [PortalUser::ABILITY], now()->addHour())->plainTextToken;

        $this->feed('/api/auth/me', $staff)->assertOk();
        $this->feed(self::EVENTS, $staff)->assertUnauthorized();
        $this->feed(self::EVENTS, $member)->assertUnauthorized();
        $this->feed('/api/vendor-usage/v1/key', $staff)->assertUnauthorized();
    }

    public function test_a_usage_token_opens_no_other_route(): void
    {
        $token = $this->feedOn();

        $this->feed(self::EVENTS, $token)->assertOk();
        $this->feed('/api/auth/me', $token)->assertUnauthorized();
        $this->feed('/api/loans', $token)->assertUnauthorized();
        $this->feed('/api/settings/vendor-usage', $token)->assertUnauthorized();
        $this->feed('/api/notifications', $token)->assertUnauthorized();
    }

    public function test_the_allow_list_refuses_other_addresses(): void
    {
        $token = $this->feedOn(['allowed_ips' => ['198.51.100.10', '2001:db8::/32', '10.20.0.0/16']]);

        $this->feed(self::EVENTS, $token, '203.0.113.7')->assertForbidden()
            ->assertExactJson(['message' => 'This address may not read the usage feed.']);
        $this->feed(self::EVENTS, $token, '198.51.100.10')->assertOk();
        $this->feed(self::EVENTS, $token, '10.20.4.5')->assertOk();
        $this->feed(self::EVENTS, $token, '2001:db8::1')->assertOk();

        app(VendorUsageSettings::class)->update(['allowed_ips' => []], $this->superAdminUser());
        $this->feed(self::EVENTS, $token, '203.0.113.7')->assertOk();
    }

    public function test_every_read_writes_one_vendor_audit_row(): void
    {
        $this->release('2026-12-01 09:00');
        $this->release('2026-12-31 18:00');
        $token = $this->feedOn();
        $before = (int) AuditLog::query()->max('id');

        $this->feed(self::EVENTS.'?since='.urlencode('2026-12-01T00:00:00+08:00').'&until='.urlencode('2027-01-01T00:00:00+08:00'), $token)->assertOk();
        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-12-01&to=2026-12-31', $token)->assertOk();
        $this->feed('/api/vendor-usage/v1/key', $token)->assertOk();
        $this->feed(self::EVENTS.'?limit=0', $token)->assertUnprocessable();
        $this->feed(self::EVENTS, 'vu_'.str_repeat('B', 43))->assertUnauthorized();

        $rows = AuditLog::query()->where('id', '>', $before)->where('action', 'vendor_usage_read')->orderBy('id')->get();
        $this->assertCount(3, $rows);

        foreach ($rows as $row) {
            $this->assertSame(AuditLogService::ACTOR_VENDOR, $row->actor_type);
            $this->assertNull($row->user_id);
            $this->assertNull($row->portal_user_id);
            $this->assertMatchesRegularExpression('/^hash:[0-9a-f]{32}$/', $row->ip_address);
            $this->assertStringNotContainsString(self::CRM_ADDRESS, json_encode($row->toArray(), JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString($token, json_encode($row->toArray(), JSON_THROW_ON_ERROR));
        }

        $this->assertSame('Vendora usage read: 2 events, Dec 1–31, 2026', $rows[0]->description);
        $this->assertSame(self::sorted(['endpoint' => 'events', 'count' => 2, 'window_from' => '2026-12-01', 'window_to' => '2026-12-31', 'amounts_shared' => false]), self::sorted($rows[0]->new_values));
        $this->assertSame('Vendora usage totals read: Dec 1–31, 2026', $rows[1]->description);
        $this->assertSame(self::sorted(['endpoint' => 'daily-totals', 'count' => 2, 'window_from' => '2026-12-01', 'window_to' => '2026-12-31', 'amounts_shared' => false]), self::sorted($rows[1]->new_values));
        $this->assertSame('Vendora usage key read', $rows[2]->description);
        $this->assertSame(self::sorted(['endpoint' => 'key', 'count' => null, 'window_from' => null, 'window_to' => null, 'amounts_shared' => false]), self::sorted($rows[2]->new_values));

        $this->actingAs($this->admin);
        $listed = collect($this->getJson('/api/audit-logs?per_page=100')->assertOk()->json('data'))->firstWhere('action', 'vendor_usage_read');
        $this->assertSame('vendor', $listed['actor_type']);
        $this->assertSame('Vendora', $listed['actor_label']);
    }

    public function test_the_token_is_limited_to_30_reads_a_minute(): void
    {
        $token = $this->feedOn();
        $this->freezeSecond();

        for ($i = 0; $i < VendorUsageServiceProvider::READS_PER_MINUTE; $i++) {
            $this->feed('/api/vendor-usage/v1/key', $token)->assertOk();
        }

        $this->feed(self::EVENTS, $token)->assertStatus(429)
            ->assertExactJson(['message' => 'Too many usage reads. Wait a minute, then try again.']);

        // Calls with no working token share their address's own bucket.
        $this->feed(self::EVENTS, null, '198.51.100.99')->assertUnauthorized();
    }

    public function test_refs_stay_the_same_when_the_token_is_rotated(): void
    {
        $this->release('2026-12-10 09:00');
        $old = $this->feedOn();
        $before = $this->feed(self::EVENTS, $old)->assertOk()->json('data.0.ref');
        $secret = $this->setting()->hmac_secret;

        $new = app(VendorUsageSettings::class)->issueToken($this->superAdminUser());

        $this->feed(self::EVENTS, $old)->assertUnauthorized();
        $this->assertSame($before, $this->feed(self::EVENTS, $new)->assertOk()->json('data.0.ref'));
        $this->assertSame($secret, $this->setting()->hmac_secret);
        $this->assertSame(1, VendorUsageToken::query()->active()->count());
    }

    public function test_an_accepted_call_moves_the_tokens_last_used_at(): void
    {
        $token = $this->feedOn();
        $this->assertNull(VendorUsageToken::query()->active()->sole()->last_used_at);

        $this->travelTo(now()->addMinutes(5));
        $this->feed('/api/vendor-usage/v1/key', $token)->assertOk();

        $this->assertSame(now()->startOfSecond()->toDateTimeString(), VendorUsageToken::query()->active()->sole()->last_used_at->toDateTimeString());
    }

    public function test_the_routes_sit_outside_the_staff_group_with_the_switch_ahead_of_the_limiter(): void
    {
        foreach (['vendor-usage.events' => 'api/vendor-usage/v1/events', 'vendor-usage.daily-totals' => 'api/vendor-usage/v1/daily-totals', 'vendor-usage.key' => 'api/vendor-usage/v1/key'] as $name => $uri) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertSame($uri, $route->uri());

            $declared = $route->gatherMiddleware();
            $this->assertNotContains('auth:sanctum', $declared);
            $this->assertContains('throttle:vendor-usage', $declared);

            $stack = array_values(array_filter(app('router')->gatherRouteMiddleware($route), 'is_string'));
            $at = fn (callable $match): int => (int) array_key_first(array_filter($stack, $match));
            $switch = $at(fn (string $m) => $m === EnsureVendorUsageFeedEnabled::class);
            $limiter = $at(fn (string $m) => $m === ThrottleRequests::class.':vendor-usage');
            $token = $at(fn (string $m) => $m === EnsureVendorUsageToken::class);

            $this->assertLessThan($limiter, $switch, 'the switch runs ahead of the limiter');
            $this->assertLessThan($token, $limiter, 'the limiter runs ahead of the token check');
        }

        $limiter = RateLimiter::limiter('api');
        $request = Request::create('/api/vendor-usage/v1/events', 'GET');
        $route = new RoutingRoute(['GET'], 'api/vendor-usage/v1/events', []);
        $route->name('vendor-usage.events');
        $request->setRouteResolver(fn () => $route);
        $this->assertInstanceOf(Unlimited::class, $limiter($request), 'the shared limiter adds no limit');
    }

    public function test_data_import_loans_never_appear(): void
    {
        $this->seedForImport();
        $product = LoanProduct::factory()->create([
            'name' => 'Salary Loan', 'interest_rate' => 3.0, 'interest_method' => 'straight', 'term' => 6,
            'frequency' => 'monthly', 'penalty_rate' => 2.0, 'grace_period_days' => 3, 'min_amount' => 1000, 'max_amount' => 1000000,
        ]);
        $run = $this->makeRun(['product_mapping' => ['Salary Loan' => $product->id]]);
        $this->makeFile($run, 'customers', [$this->customerRow('A-001')]);
        $this->makeFile($run, 'loans', [$this->loanRow('A-001', 'L-2019-0042')]);

        $processor = new CsvImportProcessor;
        for ($tick = 0; $tick < 200 && ! $processor->advance($run)->idle; $tick++) {
            $run->refresh();
        }
        $this->assertSame('completed', $run->fresh()->phase);
        $loan = Loan::query()->where('external_loan_no', 'L-2019-0042')->sole();

        $token = $this->feedOn();

        $this->assertFalse(BillableEvent::query()->where('loan_id', $loan->id)->exists());
        $this->feed(self::EVENTS, $token)->assertOk()->assertJsonCount(0, 'data');
        $this->feed('/api/vendor-usage/v1/daily-totals?from=2026-01-01&to=2026-03-31', $token)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_refused_address_spends_its_own_bucket_and_never_moves_last_used_at(): void
    {
        $token = $this->feedOn(['allowed_ips' => ['198.51.100.10']]);
        $this->freezeSecond();

        // A leaked token tried from elsewhere: refused, counted by that address.
        for ($i = 0; $i < VendorUsageServiceProvider::READS_PER_MINUTE; $i++) {
            $this->feed('/api/vendor-usage/v1/key', $token, '203.0.113.66')->assertForbidden();
        }
        $this->feed('/api/vendor-usage/v1/key', $token, '203.0.113.66')->assertStatus(429);
        $this->assertNull(VendorUsageToken::query()->active()->sole()->last_used_at);

        // The CRM's own address still has its whole 30.
        for ($i = 0; $i < VendorUsageServiceProvider::READS_PER_MINUTE; $i++) {
            $this->feed('/api/vendor-usage/v1/key', $token, '198.51.100.10')->assertOk();
        }
        $this->feed('/api/vendor-usage/v1/key', $token, '198.51.100.10')->assertStatus(429);
        $this->assertNotNull(VendorUsageToken::query()->active()->sole()->last_used_at);
    }

    /** The keys sorted: a JSON column keeps its own key order. */
    private static function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
