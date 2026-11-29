<?php

namespace Tests\Feature\Cda\Reports;

use App\Models\AccountingAccount;
use App\Models\AuditLog;
use App\Models\CdaOfficer;
use App\Models\CdaOfficerTraining;
use App\Models\CdaReport;
use App\Models\CdaReportValue;
use App\Models\CdaSetting;
use App\Services\Accounting\ChartOfAccountsSeeder;
use App\Services\Cda\Reports\ReportEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The CDA local re-check (2026-11-29):
 * - one training may be required of several positions; a training listed
 *   twice for the same position is refused;
 * - a CTE change refreshes the ATIR and ABR drafts it makes apply, as the
 *   `refresh` action does, so they don't read "Not started · 0%";
 * - money in validation and issue messages reads ₱ with two decimals and
 *   separators (₱9,500.00);
 * - the officer-training notice names a training as the Officers page does
 *   ("Governance and management").
 */
class CdaLocalRecheckFixesTest extends TestCase
{
    use CdaReportTestHelpers, SetupLendyPH;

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

    public function test_one_training_can_be_required_of_several_positions(): void
    {
        $this->putJson('/api/cda/settings', ['required_trainings' => [
            'chairperson' => ['fundamentals_of_cooperatives', 'governance_and_management'],
            'board_member' => ['fundamentals_of_cooperatives'],
        ]])->assertOk()
            ->assertJsonPath('data.required_trainings.chairperson', ['fundamentals_of_cooperatives', 'governance_and_management'])
            ->assertJsonPath('data.required_trainings.board_member', ['fundamentals_of_cooperatives']);

        $this->assertSame(['fundamentals_of_cooperatives'], CdaSetting::current()->required_trainings['board_member']);
    }

    public function test_a_training_listed_twice_for_one_position_is_refused(): void
    {
        $this->putJson('/api/cda/settings', ['required_trainings' => [
            'chairperson' => ['fundamentals_of_cooperatives', 'fundamentals_of_cooperatives'],
            'board_member' => ['fundamentals_of_cooperatives'],
        ]])->assertUnprocessable()
            ->assertJsonValidationErrors(['required_trainings.chairperson' => 'Each training is listed once for a position.'])
            ->assertJsonMissingValidationErrors('required_trainings.board_member');
    }

    public function test_a_cte_turning_valid_refreshes_atir_and_abr_at_once(): void
    {
        $period = $this->openYear();
        $atir = $this->report($period, 'atir');
        $abr = $this->report($period, 'abr');
        $this->assertFalse($atir->applicable);
        $this->assertNull($atir->refreshed_at);

        $before = AuditLog::query()->max('id') ?? 0;
        $this->putJson('/api/cda/regulatory-profile', ['tin' => '123-456-789-000', 'cte_status' => 'valid', 'cte_issued_on' => '2025-01-15', 'cte_expires_on' => '2030-01-14'])->assertOk();

        foreach ([$atir->fresh(), $abr->fresh()] as $report) {
            $this->assertTrue($report->applicable);
            $this->assertNotNull($report->refreshed_at, "{$report->report_type} was refreshed when the CTE turned valid.");
            $this->assertGreaterThan(0, $report->readiness, "{$report->report_type} no longer reads 0%.");
            $this->assertGreaterThan(0, $report->values()->count());
        }

        $this->assertSame('2030-01-14', CdaReportValue::query()->where('report_id', $atir->id)->where('field_key', 'like', '%.cte_expires_on')->value('value'), 'ATIR reads the CTE from the profile at once.');
        $refreshRows = AuditLog::query()->where('id', '>', $before)->where('action', 'cda_report_refreshed')->where('auditable_type', CdaReport::class);
        $this->assertSame([$atir->id, $abr->id], (clone $refreshRows)->orderBy('auditable_id')->pluck('auditable_id')->map(fn ($id) => (int) $id)->all(), 'Each refresh is audited once, as the user.');
        $this->assertSame([$this->admin->id], $refreshRows->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        $after = AuditLog::query()->max('id');
        $this->putJson('/api/cda/regulatory-profile', ['cte_status' => 'valid', 'cte_expires_on' => '2030-01-14'])->assertOk();
        $this->assertSame($after, AuditLog::query()->max('id'), 'Saving the same CTE again refreshes nothing and writes nothing.');
        $this->assertSame(0, CdaReport::query()->where('period_id', $period->id)->where('applicable', false)->whereNotNull('refreshed_at')->count());
    }

    public function test_a_report_past_draft_is_not_refreshed_by_a_cte_change(): void
    {
        $period = $this->openYear();
        $this->report($period, 'atir')->forceFill(['status' => 'finalized'])->save();

        $this->putJson('/api/cda/regulatory-profile', ['cte_status' => 'valid', 'cte_expires_on' => '2030-01-14'])->assertOk();

        $this->assertNull($this->report($period, 'atir')->refreshed_at);
        $this->assertNotNull($this->report($period, 'abr')->refreshed_at);
    }

    /** A CAPR-shaped template whose money rules compare manual figures. */
    private function moneyRulesCapr(): CdaReport
    {
        $definition = $this->testDefinition();
        $definition['sections'][] = ['key' => 'financial', 'title' => 'Financial', 'kind' => 'fields', 'fields' => [
            ['key' => 'total_assets', 'label' => 'Total assets', 'type' => 'money'],
            ['key' => 'liabilities_and_equity', 'label' => 'Liabilities and equity', 'type' => 'money'],
            ['key' => 'cash', 'label' => 'Cash', 'type' => 'money'],
            ['key' => 'loans', 'label' => 'Loans', 'type' => 'money'],
            ['key' => 'reserve', 'label' => 'Reserve', 'type' => 'money'],
        ]];
        $definition['rules'] = array_merge($definition['rules'], [
            ['id' => 'assets_match_fs', 'type' => 'compare', 'left' => 'total_assets', 'op' => 'eq', 'right' => 'report:financial_statements.statements.total_assets', 'severity' => 'critical', 'category' => 'accounting_mismatch', 'component' => 'accounting'],
            ['id' => 'assets_balance', 'type' => 'compare', 'left' => 'total_assets', 'op' => 'eq', 'right' => 'liabilities_and_equity', 'severity' => 'critical', 'category' => 'accounting_mismatch', 'component' => 'accounting'],
            ['id' => 'assets_add_up', 'type' => 'sum_equals', 'parts' => ['cash', 'loans'], 'total' => 'total_assets', 'severity' => 'warning', 'category' => 'accounting_mismatch', 'component' => 'accounting'],
            ['id' => 'reserve_floor', 'type' => 'min', 'field' => 'reserve', 'value' => 1500, 'severity' => 'warning', 'category' => 'invalid_data', 'component' => 'fields'],
            ['id' => 'fs_balanced', 'type' => 'check', 'check' => 'fs.balanced', 'severity' => 'critical', 'category' => 'accounting_mismatch', 'component' => 'accounting'],
            ['id' => 'tb_matches_fs', 'type' => 'check', 'check' => 'fs.tb_matches_fs', 'severity' => 'critical', 'category' => 'accounting_mismatch', 'component' => 'accounting'],
        ]);

        $report = $this->caprWithTestTemplate($definition);
        $fs = $this->report($report->period()->firstOrFail(), 'financial_statements');
        CdaReportValue::query()->updateOrCreate(['report_id' => $fs->id, 'field_key' => 'statements.total_assets'], ['value' => '12000.00']);

        $this->actingAs($this->cdaStaff())->putJson("/api/cda/reports/{$report->id}", ['fields' => [
            ['field_key' => 'financial.total_assets', 'value' => '9500.00'],
            ['field_key' => 'financial.liabilities_and_equity', 'value' => '1234567.5'],
            ['field_key' => 'financial.cash', 'value' => '1000000'],
            ['field_key' => 'financial.loans', 'value' => '234567.25'],
            ['field_key' => 'financial.reserve', 'value' => '100'],
        ]])->assertOk();

        return $report;
    }

    /** One posted journal whose lines don't balance (the totals do, so the database takes it). */
    private function unbalancedBooks(int $centavos): void
    {
        app(ChartOfAccountsSeeder::class)->seed($this->admin->id);
        $journal = DB::table('accounting_journals')->insertGetId([
            'date' => '2026-06-30', 'source' => 'manual', 'description' => 'Test entry', 'status' => 'posted',
            'total_debit' => $centavos, 'total_credit' => $centavos, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('accounting_journal_lines')->insert([
            'accounting_journal_id' => $journal, 'accounting_account_id' => AccountingAccount::query()->where('code', '1010')->value('id'),
            'line_no' => 1, 'debit' => $centavos, 'credit' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_money_in_issue_messages_reads_as_pesos(): void
    {
        $this->unbalancedBooks(1234567);
        $report = $this->moneyRulesCapr();
        app(ReportEngine::class)->refresh($report);
        $messages = collect($report->fresh()->issues)->pluck('message', 'rule_id');

        $this->assertSame("Total assets (₱9,500.00) doesn't match the Audited Financial Statements.", $messages['assets_match_fs']);
        $this->assertSame('Total assets (₱9,500.00) should equal Liabilities and equity (₱1,234,567.50).', $messages['assets_balance']);
        $this->assertSame('Cash and Loans add up to ₱1,234,567.25, not Total assets (₱9,500.00).', $messages['assets_add_up']);
        $this->assertSame('Reserve must be at least ₱1,500.00.', $messages['reserve_floor']);
        $this->assertSame("The balance sheet as of Dec 31, 2026 doesn't balance: assets differ from liabilities and equity by ₱12,345.67.", $messages['fs_balanced']);
        $this->assertSame("The trial balance as of Dec 31, 2026 doesn't balance: debits and credits differ by ₱12,345.67.", $messages['tb_matches_fs']);
    }

    public function test_counts_in_issue_messages_keep_their_own_form(): void
    {
        $this->member(['gender' => 'male']);
        $this->member(['gender' => null]);
        $definition = $this->testDefinition();
        unset($definition['rules'][0]['message']);
        $report = $this->caprWithTestTemplate($definition);
        $members = (int) CdaReportValue::query()->where('report_id', $report->id)->where('field_key', 'membership.members_total')->value('value');

        $this->assertSame(sprintf('Male and Female add up to %d, not Total members (%d).', $members - 1, $members), collect($report->issues)->firstWhere('rule_id', 'gender_sum')['message']);
    }

    public function test_the_training_notice_names_a_training_as_the_officers_page_does(): void
    {
        $this->openYear();
        CdaSetting::current()->update(['required_trainings' => ['chairperson' => ['fundamentals_of_cooperatives', 'governance_and_management']]]);
        $chair = CdaOfficer::factory()->create(['name' => 'Rosa Lim', 'position' => 'chairperson', 'term_start' => '2025-01-01']);
        CdaOfficerTraining::factory()->create(['officer_id' => $chair->id, 'requirement_key' => 'fundamentals_of_cooperatives', 'completed_on' => '2025-02-01']);
        DB::table('notifications')->delete();
        $this->cdaStaff();

        $this->artisan('cda:register-notices')->assertSuccessful();

        $body = json_decode((string) DB::table('notifications')->value('data'), true);
        $this->assertSame('Rosa Lim (Chairperson) has not completed the required training: Governance and management.', $body['body']);
    }
}
