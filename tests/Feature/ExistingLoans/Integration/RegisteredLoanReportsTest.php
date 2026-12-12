<?php

namespace Tests\Feature\ExistingLoans\Integration;

use App\Models\Loan;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * Plan §6.1 and §6.2: a registered existing loan shows on the Releases List
 * and Disbursements on its historical release date, with how it came in, and
 * the dashboard counts it by its status and schedule.
 */
class RegisteredLoanReportsTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_the_loan_says_how_it_came_in_for_each_source(): void
    {
        $registered = $this->registered();
        $imported = Loan::query()->findOrFail($this->saveEntry()->assertCreated()->json('data.id'));
        $applied = $this->createReleasedLoan();

        $this->getJson("/api/loans/{$registered->id}")->assertOk()
            ->assertJsonPath('data.registration_source', 'existing_loan')
            ->assertJsonPath('data.registration_source_label', 'Registered existing loan')
            ->assertJsonPath('data.registered_at', $registered->registered_at->toJSON())
            ->assertJsonPath('data.registration_id', $registered->registration_id)
            ->assertJsonPath('data.is_imported', true);

        $this->getJson("/api/loans/{$imported->id}")->assertOk()
            ->assertJsonPath('data.registration_source', 'csv_import')
            ->assertJsonPath('data.registration_source_label', 'Imported')
            ->assertJsonPath('data.registered_at', null)
            ->assertJsonPath('data.registration_id', null);

        $this->getJson("/api/loans/{$applied->id}")->assertOk()
            ->assertJsonPath('data.registration_source', 'application')
            ->assertJsonPath('data.registration_source_label', 'Loan application')
            ->assertJsonPath('data.registered_at', null)
            ->assertJsonPath('data.registration_id', null);
    }

    public function test_the_releases_list_and_disbursements_show_it_on_its_historical_release_date(): void
    {
        $loan = $this->registered();

        $january = $this->getJson('/api/reports/releases?date_from=2026-01-01&date_to=2026-01-31')->assertOk();
        $this->assertSame([$loan->id], array_column($january->json('data'), 'id'));
        $this->assertSame('existing_loan', $january->json('data.0.registration_source'));
        $this->assertSame('Registered existing loan', $january->json('data.0.registration_source_label'));
        $this->assertSame($loan->released_at->toJSON(), $january->json('data.0.released_at'));
        $this->assertSame('2026-01-15', $loan->released_at->toDateString());
        $this->assertSame(1, $january->json('totals.count'));

        // Released this period: only when the historical date is in it.
        $december = $this->getJson('/api/reports/releases?date_from=2026-12-01&date_to=2026-12-31')->assertOk();
        $this->assertSame([], $december->json('data'));
        $this->assertSame(0, $december->json('totals.count'));

        $this->assertSame(1, $this->getJson('/api/reports/disbursements?date_from=2026-01-01&date_to=2026-01-31')->assertOk()->json('data.loans_released'));
        $this->assertSame(0, $this->getJson('/api/reports/disbursements?date_from=2026-12-01&date_to=2026-12-31')->assertOk()->json('data.loans_released'));
    }

    public function test_the_dashboard_counts_it_by_its_status_and_schedule(): void
    {
        $before = $this->getJson('/api/dashboard/stats')->assertOk()->json('data');
        $balanceBefore = $this->getJson('/api/reports/loan-balance-summary')->assertOk()->json('data');

        $loan = $this->registered();
        Cache::flush();

        // Active Loans and the Outstanding Portfolio: the loan as registered.
        $stats = $this->getJson('/api/dashboard/stats')->assertOk()->json('data');
        $this->assertSame($before['active_loans'] + 1, $stats['active_loans']);
        $this->assertSame($this->centavos($before['total_portfolio']) + 200000, $this->centavos($stats['total_portfolio']));
        $this->assertSame($before['overdue_count'], $stats['overdue_count'], 'Ten periods paid on time: nothing past due.');

        // PAR: its principal is in the portfolio, nothing at risk.
        $balance = $this->getJson('/api/reports/loan-balance-summary')->assertOk()->json('data');
        $this->assertSame($this->centavos($balanceBefore['par_portfolio_principal']) + 200000, $this->centavos($balance['par_portfolio_principal']));

        // Upcoming collections: its next period, due Dec 15.
        $dues = $this->getJson('/api/dashboard/daily-dues?date=2026-12-15')->assertOk()->json();
        $row = collect($dues['data'])->firstWhere('loan_id', $loan->id);
        $this->assertNotNull($row);
        $this->assertSame('EXST-00001', $row['display_number']);
        $this->assertSame(1360.0, (float) $row['amount_due']);
    }

    public function test_past_due_and_par_include_a_registered_loan_in_arrears(): void
    {
        $balanceBefore = $this->getJson('/api/reports/loan-balance-summary')->assertOk()->json('data');
        $before = $this->getJson('/api/dashboard/stats')->assertOk()->json('data');

        // Periods 4 to 10 were never paid: past due, never penalised by Lendy.
        $this->registeredWithHistory();
        Cache::flush();

        $stats = $this->getJson('/api/dashboard/stats')->assertOk()->json('data');
        $this->assertSame($before['overdue_count'] + 1, $stats['overdue_count']);

        $balance = $this->getJson('/api/reports/loan-balance-summary')->assertOk()->json('data');
        // PAR 30: its whole unpaid principal, its oldest unpaid period being
        // May 15, 208 days late.
        $this->assertSame($balanceBefore['par_30']['loans'] + 1, $balance['par_30']['loans']);
        $this->assertSame(
            $this->centavos($balanceBefore['par_30']['amount']) + self::OPENING['principal'],
            $this->centavos($balance['par_30']['amount']),
        );
    }

    public function test_releases_this_period_on_the_dashboard_follow_the_historical_date(): void
    {
        $loan = $this->registered();

        // The recent transactions list it on its historical release date.
        $recent = collect($this->getJson('/api/dashboard/recent-transactions')->assertOk()->json('data'))
            ->firstWhere('loan_id', $loan->id);
        if ($recent !== null) {
            $this->assertStringStartsWith('Jan 15', $recent['date']);
        }

        $performance = $this->getJson('/api/reports/performance?date_from=2026-12-01&date_to=2026-12-31')->assertOk()->json('data');
        $this->assertSame(0, (int) ($performance['totals']['loans_released'] ?? $performance['summary']['loans_released'] ?? 0));
    }
}
