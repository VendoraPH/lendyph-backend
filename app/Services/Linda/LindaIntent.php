<?php

namespace App\Services\Linda;

use App\Services\Linda\Tools\LindaToolPeriod;
use App\Services\Linda\Tools\LindaToolRegistry;
use App\Services\Modules\FeatureSwitches;

/**
 * What a Linda question is about. A topic answered by a tool takes its module
 * and period from the tool's own description (LindaToolRegistry).
 *
 * The names of the frontend's `LindaIntent` union (lendyph-frontend
 * src/types/linda.ts), plus round 3's, round 4's (reminders) and the finish
 * run's (credit scoring) own, which the union accepts as plain strings and
 * the panel treats alike. The deterministic matcher answers five of them; the
 * model may choose any.
 */
enum LindaIntent: string
{
    case CollectionSummary = 'collection_summary';
    case CollectionDetails = 'collection_details';
    case LoanSummary = 'loan_summary';
    case LoanDetails = 'loan_details';
    case BorrowerLookup = 'borrower_lookup';
    case BorrowerSummary = 'borrower_summary';
    case OverdueAccounts = 'overdue_accounts';
    case DisbursementSummary = 'disbursement_summary';
    case TransactionLookup = 'transaction_lookup';
    case IncomeSummary = 'income_summary';
    case ExpenseSummary = 'expense_summary';
    case BranchPerformance = 'branch_performance';
    case OfficerPerformance = 'officer_performance';
    case CollectionEfficiency = 'collection_efficiency';
    case PortfolioSummary = 'portfolio_summary';
    case GeneralLendingSummary = 'general_lending_summary';
    case SavingsSummary = 'savings_summary';
    case ShareCapitalSummary = 'share_capital_summary';
    case CdaSummary = 'cda_summary';
    case ReminderSummary = 'reminder_summary';
    case CreditScoringSummary = 'credit_scoring_summary';
    case LoanApplications = 'loan_applications';
    case SavingsMaturities = 'savings_maturities';
    case PaymentBreakdown = 'payment_breakdown';
    case LoanSettingChanges = 'loan_setting_changes';
    case HowTo = 'how_to';
    case OpenQuestion = 'open_question';
    case UnsupportedQuestion = 'unsupported_question';

    /**
     * The side-menu module this topic belongs to (Menu Visibility, finish run
     * round 6): while that module is hidden, Linda answers the topic with a
     * short local answer and no figure or link. A tool names its own
     * (LindaTool::$module). Null for how-to, open and unsupported questions,
     * which have none, and for a reserved topic, which is never answered. No
     * default: any other topic with no tool must fail, not show a hidden module.
     */
    public function module(): ?string
    {
        return LindaToolRegistry::tool($this)?->module ?? match ($this) {
            self::TransactionLookup => 'payments',
            self::LoanDetails => 'loans',
            self::BorrowerLookup => 'members',
            self::HowTo, self::OpenQuestion, self::UnsupportedQuestion => null,
            self::LoanApplications, self::SavingsMaturities, self::PaymentBreakdown, self::LoanSettingChanges => null,
        };
    }

    /**
     * Whether this topic is only kept for a pack's tool, which is missing or
     * off: it is never offered or answered, and naming it is an unsupported
     * question.
     */
    public function isReserved(): bool
    {
        return in_array($this, [self::LoanApplications, self::SavingsMaturities, self::PaymentBreakdown, self::LoanSettingChanges], true)
            && LindaToolRegistry::classFor($this) === null;
    }

    /** The topic with this name, or null when there is none or it is reserved (isReserved()). */
    public static function known(string $name): ?self
    {
        $intent = self::tryFrom($name);

        return $intent?->isReserved() === true ? null : $intent;
    }

    /** Whether its tool answers periods still to come (LindaTool::$takesFuture). */
    public function takesFuture(): bool
    {
        return LindaToolRegistry::tool($this)?->takesFuture === true;
    }

    /**
     * Whether a question of this kind is read for a period at all. Overdue
     * accounts, active loans and the portfolio are as of today, so any period words a
     * question or the model gives them are ignored, never refused or called
     * unclear; an unsupported question has no period either, and nor does a
     * lookup (a member, a loan or a receipt), which is about one record.
     * Savings take one since round 4 (deposits and withdrawals over it, and the
     * balances at its end); with none, they are as of today. Reminders count a
     * day or a period, today with none. Credit scoring is as of today. Each tool
     * says so itself (LindaTool::$period); of the rest, only an open question
     * takes one.
     */
    public function takesPeriod(): bool
    {
        $tool = LindaToolRegistry::tool($this);

        return $tool === null ? $this === self::OpenQuestion : $tool->period !== LindaToolPeriod::None;
    }

    /**
     * The three lookups (a member, a loan or a receipt): the server answers
     * them itself (LindaLookup), and a follow-up never carries one on, since
     * a lookup is about one record and takes no period.
     */
    public function isLookup(): bool
    {
        return match ($this) {
            self::BorrowerLookup, self::LoanDetails, self::TransactionLookup => true,
            default => false,
        };
    }

    /**
     * The LindaLookupRequest kind a lookup intent asks for (a member, a loan
     * or a receipt), or null for any other intent.
     *
     * @return 'member'|'loan'|'receipt'|null
     */
    public function lookupKind(): ?string
    {
        return match ($this) {
            self::BorrowerLookup => LindaLookupRequest::MEMBER,
            self::LoanDetails => LindaLookupRequest::LOAN,
            self::TransactionLookup => LindaLookupRequest::RECEIPT,
            default => null,
        };
    }

    /**
     * Whether a question of this kind that names no period means this month:
     * the figures over a period Linda answers (collections, payments,
     * disbursements, collection efficiency, branch and officer performance
     * and the summary). Overdue accounts and active loans are as of now, so
     * they have none.
     */
    public function defaultsToThisMonth(): bool
    {
        $tool = LindaToolRegistry::tool($this);

        return $tool === null ? $this === self::OpenQuestion : $tool->period === LindaToolPeriod::ThisMonth;
    }

    /**
     * The intents a model may return: every one, except the reserved topics,
     * and open_question while open questions (LINDA_OPEN_QUESTIONS) are off,
     * so with both switches off the model is asked exactly as before.
     *
     * @return list<self>
     */
    public static function offered(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $intent) => ! $intent->isReserved() && ($intent !== self::OpenQuestion || self::openQuestionsOn()),
        ));
    }

    /**
     * Whether open questions are on: their deploy ceiling
     * (`linda.open_questions`) AND their runtime switch (Vendora Settings
     * Link, feature.linda_open_questions).
     */
    public static function openQuestionsOn(): bool
    {
        return app(FeatureSwitches::class)->enabled('linda_open_questions');
    }
}
