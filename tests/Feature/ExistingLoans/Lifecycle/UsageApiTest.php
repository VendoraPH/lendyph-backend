<?php

namespace Tests\Feature\ExistingLoans\Lifecycle;

use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\Loan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Settings → Usage (plan §4, D6): the month's billable events for the site's
 * own admin (`usage:view` + `branches:view_all`), with totals per type, and a
 * CSV export (API and `usage:export`) for Vendora's CRM that carries billing
 * metadata only, never the loan, the member or the amount lent, ending with a
 * SHA-256 checksum. Each export is audited.
 */
class UsageApiTest extends TestCase
{
    use BuildsRegistrations;

    private Loan $registeredLoan;

    private Loan $releasedLoan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();

        // November: one release. December: a registration, voided the same day.
        $this->travelTo(Carbon::parse('2026-11-20 10:00', 'Asia/Manila'));
        $this->releasedLoan = $this->createReleasedLoan();
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Asia/Manila'));
        $this->registeredLoan = $this->registered();
        $this->patchJson("/api/loans/{$this->registeredLoan->id}/void")->assertOk();
    }

    public function test_the_month_lists_its_events_with_totals_per_type(): void
    {
        $charge = BillableEvent::query()->where('loan_id', $this->registeredLoan->id)->where('entry', 'charge')->sole();
        $reversal = BillableEvent::query()->where('reverses_event_id', $charge->id)->sole();

        $response = $this->getJson('/api/usage/events?month=2026-12')->assertOk();

        $response->assertJsonPath('meta.month', '2026-12')
            ->assertJsonPath('meta.month_label', 'December 2026')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.list_amount', '0.00')
            ->assertJsonPath('meta.totals', [
                ['event_type' => 'existing_loan_registration', 'label' => 'Existing loan registration', 'charges' => 1, 'reversals' => 1, 'count' => 0, 'list_amount' => '0.00'],
                ['event_type' => 'loan_release', 'label' => 'Loan release', 'charges' => 0, 'reversals' => 0, 'count' => 0, 'list_amount' => '0.00'],
            ]);

        $this->assertSame([
            'uuid' => $charge->uuid,
            'event_type' => 'existing_loan_registration',
            'event_type_label' => 'Existing loan registration',
            'entry' => 'charge',
            'entry_label' => 'Charge',
            'occurred_at' => '2026-12-09T10:00:00+08:00',
            'billing_period' => '2026-12',
            'list_amount' => '20.00',
            'currency' => 'PHP',
            'reverses_uuid' => null,
            'loan_display_number' => 'EXST-00001',
        ], $response->json('data.0'));
        $this->assertSame($charge->uuid, $response->json('data.1.reverses_uuid'));
        $this->assertSame($reversal->uuid, $response->json('data.1.uuid'));
        $this->assertSame('-20.00', $response->json('data.1.list_amount'));

        $november = $this->getJson('/api/usage/events?month=2026-11')->assertOk();
        $november->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.event_type', 'loan_release')
            ->assertJsonPath('data.0.loan_display_number', $this->releasedLoan->displayNumber())
            ->assertJsonPath('meta.totals.1', ['event_type' => 'loan_release', 'label' => 'Loan release', 'charges' => 1, 'reversals' => 0, 'count' => 1, 'list_amount' => '0.00']);
    }

    public function test_the_month_is_checked_in_words(): void
    {
        foreach (['', '2026-13', '2026-1', '12-2026', 'December'] as $month) {
            $this->getJson('/api/usage/events?month='.$month)
                ->assertUnprocessable()
                ->assertJsonPath('errors.month.0', 'Choose a month as YYYY-MM, for example 2026-12.');
        }

        $this->getJson('/api/usage/export?month=2026-13')->assertUnprocessable();
    }

    public function test_it_needs_usage_view_and_every_branch(): void
    {
        $refusal = 'The usage page needs the permission to view usage and access to every branch.';

        foreach ([['usage:view'], ['branches:view_all']] as $permissions) {
            $user = $this->staffWith($permissions, [$this->branch->id]);

            $this->actingAs($user)->getJson('/api/usage/events?month=2026-12')->assertForbidden()->assertJsonPath('message', $refusal);
            $this->actingAs($user)->getJson('/api/usage/export?month=2026-12')->assertForbidden()->assertJsonPath('message', $refusal);
        }

        $this->assertSame(0, AuditLog::query()->where('action', 'usage_exported')->count());

        $headOffice = $this->staffWith(['usage:view', 'branches:view_all'], [$this->branch->id]);
        $this->actingAs($headOffice)->getJson('/api/usage/events?month=2026-12')->assertOk();
    }

    public function test_the_export_carries_billing_metadata_only_and_ends_with_its_checksum(): void
    {
        $response = $this->get('/api/usage/export?month=2026-12', ['Accept' => 'application/json'])->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('usage-2026-12.csv', (string) $response->headers->get('Content-Disposition'));

        $csv = (string) $response->getContent();
        $lines = explode("\n", rtrim($csv, "\n"));
        $checksumLine = array_pop($lines);
        $body = implode("\n", $lines)."\n";

        $this->assertSame('uuid,event_type,entry,occurred_at,billing_period,list_amount,currency,reverses_uuid', $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertSame('sha256,'.hash('sha256', $body), $checksumLine);
        $this->assertSame(hash('sha256', $body), $response->headers->get('X-Checksum-SHA256'));

        $charge = BillableEvent::query()->where('loan_id', $this->registeredLoan->id)->where('entry', 'charge')->sole();
        $this->assertSame("{$charge->uuid},existing_loan_registration,charge,2026-12-09T10:00:00+08:00,2026-12,20.00,PHP,", $lines[1]);
        $this->assertStringEndsWith(',2026-12,-20.00,PHP,'.$charge->uuid, $lines[2]);

        // Never the loan, the member or the amount lent.
        $member = $this->registeredLoan->borrower;
        foreach (['OLD-0001', $member->borrower_code, $member->last_name, '12000.00'] as $private) {
            $this->assertStringNotContainsString($private, $csv);
        }

        $audit = AuditLog::query()->where('action', 'usage_exported')->sole();
        $this->assertSame($this->admin->id, $audit->user_id);
        $this->assertSame('Usage for December 2026 exported: 2 events, SHA-256 '.hash('sha256', $body).'.', $audit->description);
    }

    public function test_the_console_export_matches_the_api_and_is_audited_as_a_system_change(): void
    {
        $api = $this->get('/api/usage/export?month=2026-12', ['Accept' => 'application/json']);
        $apiCsv = (string) $api->getContent();

        $this->assertSame(0, Artisan::call('usage:export', ['--month' => '2026-12']));
        $this->assertSame($apiCsv, Artisan::output());

        $rows = AuditLog::query()->where('action', 'usage_exported')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNull($rows[1]->user_id);
        $this->assertStringStartsWith('Usage for December 2026 exported from the console: 2 events', (string) $rows[1]->description);

        $this->assertSame(1, Artisan::call('usage:export', ['--month' => 'soon']));
        $this->assertCount(2, AuditLog::query()->where('action', 'usage_exported')->get());
    }
}
