<?php

namespace Tests\Unit\Linda;

use App\Services\Linda\LindaIntent;

/**
 * The backend's intent names are exactly the frontend's `LindaIntent` union
 * (lendyph-frontend src/types/linda.ts), so a reply never carries a name the
 * panel doesn't know.
 *
 * With every pack off, so a pack's own tool never changes these lists.
 */
class LindaIntentTest extends LindaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.packs', []);
    }

    public function test_the_intents_are_exactly_these(): void
    {
        $this->assertSame([
            'collection_summary',
            'collection_details',
            'loan_summary',
            'loan_details',
            'borrower_lookup',
            'borrower_summary',
            'overdue_accounts',
            'disbursement_summary',
            'transaction_lookup',
            'income_summary',
            'expense_summary',
            'branch_performance',
            'officer_performance',
            'collection_efficiency',
            'portfolio_summary',
            'general_lending_summary',
            'savings_summary',
            'share_capital_summary',
            'cda_summary',
            'reminder_summary',
            'credit_scoring_summary',
            'loan_applications',
            'savings_maturities',
            'payment_breakdown',
            'loan_setting_changes',
            'how_to',
            'open_question',
            'unsupported_question',
        ], array_map(fn (LindaIntent $intent) => $intent->value, LindaIntent::cases()));
    }

    public function test_figures_over_a_period_default_to_this_month(): void
    {
        $defaulting = array_values(array_filter(
            LindaIntent::cases(),
            fn (LindaIntent $intent) => $intent->defaultsToThisMonth(),
        ));

        $this->assertSame([
            LindaIntent::CollectionSummary,
            LindaIntent::CollectionDetails,
            LindaIntent::DisbursementSummary,
            LindaIntent::IncomeSummary,
            LindaIntent::ExpenseSummary,
            LindaIntent::BranchPerformance,
            LindaIntent::OfficerPerformance,
            LindaIntent::CollectionEfficiency,
            LindaIntent::GeneralLendingSummary,
            LindaIntent::OpenQuestion,
        ], $defaulting);
    }

    public function test_lookups_and_as_of_today_answers_take_no_period(): void
    {
        $timeless = array_values(array_filter(
            LindaIntent::cases(),
            fn (LindaIntent $intent) => ! $intent->takesPeriod(),
        ));

        $this->assertSame([
            LindaIntent::LoanSummary,
            LindaIntent::LoanDetails,
            LindaIntent::BorrowerLookup,
            LindaIntent::OverdueAccounts,
            LindaIntent::TransactionLookup,
            LindaIntent::PortfolioSummary,
            LindaIntent::ShareCapitalSummary,
            LindaIntent::CdaSummary,
            LindaIntent::CreditScoringSummary,
            LindaIntent::LoanApplications,
            LindaIntent::SavingsMaturities,
            LindaIntent::PaymentBreakdown,
            LindaIntent::LoanSettingChanges,
            LindaIntent::HowTo,
            LindaIntent::UnsupportedQuestion,
        ], $timeless);
    }
}
