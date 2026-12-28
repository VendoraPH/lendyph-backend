<?php

namespace Tests\Feature\Linda;

use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Tools\Packs\LindaPacks;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;

/**
 * Who may ask about each topic, written out by hand: the permissions, the
 * refusal's words, the name the question log records and the menu module. The
 * table is typed here and not read from the code, so a change to a topic's
 * access can't pass unnoticed. A pack's rows are in its own file,
 * tests/Fixtures/linda/packs/<pack>.access.php, and every pack is on here.
 */
class LindaTopicAccessTest extends LindaTopicTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.packs', array_keys(app(LindaPacks::class)->all()));
    }

    /**
     * Each topic: the sets of permissions that open it (holding any one whole
     * set is enough), its words in a refusal, its logged name and its module.
     *
     * @return array<string, array{string, list<list<string>>, string, string, string}>
     */
    public static function topics(): array
    {
        $topics = [
            ['collection_summary', [['reports:view']], 'collection figures', 'CollectionSummaryAnswer', 'payments'],
            ['collection_details', [['payments:view']], 'payment details', 'PaymentsAnswer', 'payments'],
            ['loan_summary', [['loans:view']], 'loan figures', 'LoanSummaryAnswer', 'loans'],
            ['borrower_summary', [['borrowers:view'], ['reports:view']], 'member figures', 'MemberSummaryAnswer', 'members'],
            ['overdue_accounts', [['reports:view', 'loans:view']], 'overdue figures', 'OverdueAccountsAnswer', 'loans'],
            ['disbursement_summary', [['reports:view']], 'disbursement figures', 'DisbursementSummaryAnswer', 'loans'],
            ['income_summary', [['reports:view']], 'income figures', 'IncomeSummaryAnswer', 'accounting'],
            ['expense_summary', [['expenses:view']], 'expense figures', 'ExpenseSummaryAnswer', 'accounting'],
            ['branch_performance', [['reports:view']], 'performance figures', 'BranchPerformanceAnswer', 'reports'],
            ['officer_performance', [['reports:view']], 'performance figures', 'OfficerPerformanceAnswer', 'reports'],
            ['collection_efficiency', [['reports:view']], 'collection efficiency figures', 'CollectionEfficiencyAnswer', 'reports'],
            ['portfolio_summary', [['reports:view']], 'portfolio figures', 'PortfolioSummaryAnswer', 'reports'],
            ['general_lending_summary', [['reports:view']], 'lending summary', 'GeneralLendingSummaryAnswer', 'loans'],
            ['savings_summary', [['savings:view']], 'savings figures', 'SavingsSummaryAnswer', 'savings'],
            ['share_capital_summary', [['share_capital:view']], 'share capital figures', 'ShareCapitalSummaryAnswer', 'share_capital'],
            ['cda_summary', [['cda:view', 'branches:view_all']], 'CDA reports', 'CdaSummaryAnswer', 'cda'],
            ['reminder_summary', [['reminders:view']], 'reminder figures', 'ReminderSummaryAnswer', 'loans.reminders'],
            ['credit_scoring_summary', [['credit_scoring:view']], 'credit scoring figures', 'CreditScoringSummaryAnswer', 'credit_scoring'],
        ];

        foreach (glob(dirname(__DIR__, 2).'/Fixtures/linda/packs/*.access.php') ?: [] as $file) {
            array_push($topics, ...require $file);
        }

        return array_combine(array_column($topics, 0), $topics);
    }

    /** @param  list<list<string>>  $opens */
    #[DataProvider('topics')]
    public function test_a_topic_opens_only_with_its_own_permissions(string $topic, array $opens, string $subject, string $logged, string $module): void
    {
        $intent = LindaIntent::from($topic);
        $refusal = LindaWording::denied($subject);

        $this->assertSame($module, $intent->module());

        // Every other permission of the app together still opens nothing here.
        $others = array_diff(Permission::query()->pluck('name')->all(), array_merge(...$opens));
        $this->assertRefused($refusal, $logged, $intent, array_values($others));

        foreach ($opens as $permissions) {
            $this->assertNotSame($refusal, $this->ask($this->userWith($permissions), $intent)->answer);

            foreach (count($permissions) > 1 ? $permissions : [] as $missing) {
                $this->assertRefused($refusal, $logged, $intent, array_values(array_diff($permissions, [$missing])));
            }
        }
    }

    /** @param  list<string>  $permissions */
    private function assertRefused(string $refusal, string $logged, LindaIntent $intent, array $permissions): void
    {
        $reply = $this->ask($this->userWith($permissions), $intent);

        $this->assertSame($refusal, $reply->answer);
        $this->assertSame('denied', $reply->outcome);
        $this->assertSame($intent, LindaIntent::from($reply->intent));
        $this->assertSame($logged, $reply->answerFunction);
        $this->assertSame([], $reply->blocks);
        $this->assertSame([], $reply->links);
    }
}
