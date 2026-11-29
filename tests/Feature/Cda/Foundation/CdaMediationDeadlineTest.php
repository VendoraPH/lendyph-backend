<?php

namespace Tests\Feature\Cda\Foundation;

use App\Models\AuditLog;
use App\Models\CdaReport;
use App\Models\CdaSetting;
use App\Services\Cda\Deadlines;
use App\Services\Cda\MediationDeadlineCorrection;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Mediation and conciliation reports are due 15 days after each half (CDA MC
 * No. 2013-20 §15; Revised IRR of RA 9520, Rule 7 §4.3.3(d)), not 30: new
 * periods, the setting, and the one correction of open reports on the old
 * date. Submitted reports keep theirs.
 */
class CdaMediationDeadlineTest extends TestCase
{
    use CdaTestHelpers, SetupLendyPH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_new_period_puts_mediation_15_days_after_each_half(): void
    {
        $this->assertSame(15, CdaSetting::current()->mediation_deadline_days);
        $this->assertSame(15, CdaSetting::DEFAULTS['mediation_deadline_days']);

        $this->postJson('/api/cda/periods', ['year' => 2026])->assertCreated();

        $mediation = CdaReport::query()->where('report_type', 'mediation')->get()->keyBy('part');
        $this->assertSame('2026-07-15', $mediation['h1']->default_due_on->toDateString());
        $this->assertSame('2027-01-15', $mediation['h2']->default_due_on->toDateString());
        $this->assertSame('2027-01-15', app(Deadlines::class)->forInstance(2026, 'mediation', 'h2', CdaSetting::current()));

        // The calendar and the dashboard read the same dates.
        $calendar = $this->getJson('/api/cda/periods/2026/calendar')->assertOk()->json('data');
        $this->assertSame(['2026-07-15', '2027-01-15'], collect($calendar)->where('report_type', 'mediation')->pluck('effective_deadline')->sort()->values()->all());
    }

    public function test_the_correction_moves_open_reports_on_the_old_date_and_keeps_the_rest(): void
    {
        $this->postJson('/api/cda/periods', ['year' => 2025])->assertCreated();
        $this->postJson('/api/cda/periods', ['year' => 2026])->assertCreated();
        CdaSetting::query()->update(['mediation_deadline_days' => 30]);

        $report = fn (int $year, string $part): CdaReport => CdaReport::query()
            ->whereHas('period', fn ($q) => $q->where('year', $year))
            ->where('report_type', 'mediation')->where('part', $part)->firstOrFail();

        // As the 30-day rule left them.
        foreach ([[2025, 'h1'], [2025, 'h2'], [2026, 'h1'], [2026, 'h2']] as [$year, $part]) {
            $report($year, $part)->forceFill(['default_due_on' => MediationDeadlineCorrection::due($year, $part, 30)])->save();
        }
        $report(2025, 'h1')->forceFill(['status' => CdaReport::STATUS_SUBMITTED])->save();
        $report(2025, 'h2')->forceFill(['status' => CdaReport::STATUS_FINALIZED])->save();
        $report(2026, 'h1')->forceFill(['status' => CdaReport::STATUS_APPROVED])->save();
        $logs = AuditLog::count();

        $this->artisan('cda:mediation-deadline', ['--dry-run' => true])
            ->expectsOutputToContain('Setting: would move from 30 to 15 days')
            ->expectsOutputToContain('Would move 2 report(s); 2 left as they are.')
            ->assertSuccessful();
        $this->assertSame($logs, AuditLog::count());
        $this->assertSame(30, CdaSetting::current()->mediation_deadline_days);

        $this->artisan('cda:mediation-deadline')->expectsOutputToContain('Moved 2 report(s); 2 left as they are.')->assertSuccessful();

        $this->assertSame(15, CdaSetting::current()->mediation_deadline_days);
        $this->assertSame('2025-07-30', $report(2025, 'h1')->default_due_on->toDateString(), 'A submitted report keeps its date.');
        $this->assertSame('2026-01-30', $report(2025, 'h2')->default_due_on->toDateString(), 'A finalized report keeps its date.');
        $this->assertSame('2026-07-15', $report(2026, 'h1')->default_due_on->toDateString());
        $this->assertSame('2027-01-15', $report(2026, 'h2')->default_due_on->toDateString());

        $rows = AuditLog::query()->where('id', '>', 0)->orderByDesc('id')->limit(3)->get();
        $this->assertSame($logs + 3, AuditLog::count());
        foreach ($rows as $row) {
            $this->assertNull($row->user_id, 'A system change.');
            $this->assertStringContainsString('MC No. 2013-20', (string) $row->description);
        }

        // A second run changes nothing.
        $this->artisan('cda:mediation-deadline')->expectsOutputToContain('Moved 0 report(s)')->assertSuccessful();
        $this->assertSame($logs + 3, AuditLog::count());
    }

    public function test_a_value_staff_chose_and_an_override_are_kept(): void
    {
        $this->postJson('/api/cda/periods', ['year' => 2026])->assertCreated();
        CdaSetting::query()->update(['mediation_deadline_days' => 45]);
        $h1 = CdaReport::query()->where('report_type', 'mediation')->where('part', 'h1')->firstOrFail();
        $h1->forceFill(['default_due_on' => '2026-08-14', 'due_override_on' => '2026-08-31'])->save();

        $result = app(MediationDeadlineCorrection::class)->run(false);

        $this->assertFalse($result['setting']['changed']);
        $this->assertSame('a value staff chose', $result['setting']['reason']);
        $this->assertSame(45, CdaSetting::current()->mediation_deadline_days);
        $this->assertSame('2026-08-14', $h1->fresh()->default_due_on->toDateString());
        $this->assertSame('2026-08-31', $h1->fresh()->due_override_on->toDateString());
    }
}
