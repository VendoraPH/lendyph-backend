<?php

namespace App\Services\Linda\Tools;

use App\Services\Linda\Answers\Answer;
use App\Services\Linda\Answers\BranchPerformanceAnswer;
use App\Services\Linda\Answers\CdaSummaryAnswer;
use App\Services\Linda\Answers\CollectionEfficiencyAnswer;
use App\Services\Linda\Answers\CollectionSummaryAnswer;
use App\Services\Linda\Answers\CreditScoringSummaryAnswer;
use App\Services\Linda\Answers\DisbursementSummaryAnswer;
use App\Services\Linda\Answers\ExpenseSummaryAnswer;
use App\Services\Linda\Answers\GeneralLendingSummaryAnswer;
use App\Services\Linda\Answers\IncomeSummaryAnswer;
use App\Services\Linda\Answers\LoanSummaryAnswer;
use App\Services\Linda\Answers\MemberSummaryAnswer;
use App\Services\Linda\Answers\OfficerPerformanceAnswer;
use App\Services\Linda\Answers\OverdueAccountsAnswer;
use App\Services\Linda\Answers\PaymentsAnswer;
use App\Services\Linda\Answers\PortfolioSummaryAnswer;
use App\Services\Linda\Answers\ReminderSummaryAnswer;
use App\Services\Linda\Answers\SavingsSummaryAnswer;
use App\Services\Linda\Answers\ShareCapitalSummaryAnswer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\Tools\Packs\LindaPacks;

/**
 * Every tool Linda answers a topic with: her own, and those of the packs that
 * are on (LindaPacks). A new one is its class, its line in its pack and its
 * LindaIntent case; LindaToolRegistryTest fails when one is missing.
 *
 * Lookups, how-to, open and unsupported questions are not tools: they have no
 * figures of their own to describe (LindaPrompt::OTHER_INTENTS).
 */
final class LindaToolRegistry
{
    /**
     * In the order an open question's facts pack reads its topics. The answer
     * format lists those topics in this order too, so moving a line changes
     * what the provider is sent.
     *
     * @var list<class-string<Answer>>
     */
    private const TOOLS = [
        GeneralLendingSummaryAnswer::class,
        CollectionSummaryAnswer::class,
        PaymentsAnswer::class,
        CollectionEfficiencyAnswer::class,
        DisbursementSummaryAnswer::class,
        LoanSummaryAnswer::class,
        OverdueAccountsAnswer::class,
        PortfolioSummaryAnswer::class,
        BranchPerformanceAnswer::class,
        OfficerPerformanceAnswer::class,
        MemberSummaryAnswer::class,
        IncomeSummaryAnswer::class,
        ExpenseSummaryAnswer::class,
        SavingsSummaryAnswer::class,
        ShareCapitalSummaryAnswer::class,
        CdaSummaryAnswer::class,
        ReminderSummaryAnswer::class,
        CreditScoringSummaryAnswer::class,
    ];

    /** @var array<string, class-string<Answer>>|null self::TOOLS by topic, built once: only the packs' tools change with the switch */
    private static ?array $byTopic = null;

    /** @return list<class-string<Answer>> Linda's own tools, then those of the packs that are on */
    public static function classes(): array
    {
        return [...self::TOOLS, ...self::packClasses()];
    }

    /** @return list<LindaTool> the tools of the packs that are on */
    public static function packTools(): array
    {
        return array_map(fn (string $class): LindaTool => $class::tool(), self::packClasses());
    }

    /** @return list<string> the topics that take a period still to come */
    public static function futureTopics(): array
    {
        return array_values(array_map(
            fn (LindaTool $tool): string => $tool->intent->value,
            array_filter(self::packTools(), fn (LindaTool $tool): bool => $tool->takesFuture),
        ));
    }

    /** @return array<string, list<string>> the choices of each topic that has some */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::packTools() as $tool) {
            if ($tool->choices !== []) {
                // PHP keeps a key of digits as a number; the answer format takes text.
                $choices[$tool->intent->value] = array_map(strval(...), array_keys($tool->choices));
            }
        }

        return $choices;
    }

    /** @return class-string<Answer>|null the class that answers $intent, or null when it isn't a tool's */
    public static function classFor(LindaIntent $intent): ?string
    {
        if (self::$byTopic === null) {
            $byTopic = [];
            foreach (self::TOOLS as $class) {
                $byTopic[$class::tool()->intent->value] = $class;
            }

            self::$byTopic = $byTopic;
        }

        return self::$byTopic[$intent->value]
            ?? array_find(self::packClasses(), fn (string $class): bool => $class::tool()->intent === $intent);
    }

    /** @return list<class-string<Answer>> */
    private static function packClasses(): array
    {
        return array_merge(...array_map(
            fn (string $pack): array => $pack::tools(),
            array_values(app(LindaPacks::class)->active()),
        ));
    }

    public static function tool(LindaIntent $intent): ?LindaTool
    {
        $class = self::classFor($intent);

        return $class === null ? null : $class::tool();
    }

    /** @return list<LindaIntent> the topics an open question's facts pack may read, in order */
    public static function openQuestionTopics(): array
    {
        $topics = [];
        foreach (self::classes() as $class) {
            if ($class::tool()->inOpenQuestions) {
                $topics[] = $class::tool()->intent;
            }
        }

        return $topics;
    }
}
