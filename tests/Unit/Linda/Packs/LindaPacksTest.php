<?php

namespace Tests\Unit\Linda\Packs;

use App\Services\Linda\LindaHistory;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaMatcher;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Model\FakeModel;
use App\Services\Linda\Model\LindaModelRequest;
use App\Services\Linda\Model\LindaPrompt;
use App\Services\Linda\Tools\LindaToolRegistry;
use App\Services\Linda\Tools\Packs\LindaPacks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\Linda\LindaTestCase;

/**
 * Tool packs (LINDA_PACKS): what a pack that is on adds, and that one that is
 * off adds nothing, seen through the sample pack.
 */
class LindaPacksTest extends LindaTestCase
{
    use WithSamplePack;

    private const RESERVED = [LindaIntent::LoanApplications, LindaIntent::SavingsMaturities, LindaIntent::PaymentBreakdown, LindaIntent::LoanSettingChanges];

    protected function setUp(): void
    {
        parent::setUp();
        $this->atManila('2026-11-17 10:00');
        config()->set('linda.open_questions', true);
    }

    public function test_the_real_packs_are_these_and_all_are_off(): void
    {
        $this->assertSame(['loans', 'savings', 'payments', 'settings', 'guides'], array_keys(app(LindaPacks::class)->all()));
        $this->assertSame([], (require config_path('linda.php'))['packs']);
        $this->assertSame([], app(LindaPacks::class)->active());
        $this->assertCount(18, LindaToolRegistry::classes());
        $this->assertSame([], LindaToolRegistry::packTools());
    }

    public function test_the_switch_is_a_comma_separated_list(): void
    {
        $before = [$_ENV['LINDA_PACKS'] ?? null, $_SERVER['LINDA_PACKS'] ?? null];

        try {
            $_ENV['LINDA_PACKS'] = $_SERVER['LINDA_PACKS'] = ' Savings, loans,,typo ';
            $this->assertSame(['savings', 'loans', 'typo'], (require config_path('linda.php'))['packs']);
        } finally {
            [$_ENV['LINDA_PACKS'], $_SERVER['LINDA_PACKS']] = $before;
        }
    }

    public function test_an_unknown_name_turns_nothing_on_and_the_order_is_the_packs_own(): void
    {
        config()->set('linda.packs', ['typo', 'savings', 'loans']);
        $this->assertSame(['loans', 'savings'], array_keys(app(LindaPacks::class)->active()));

        config()->set('linda.packs', null);
        $this->assertSame([], app(LindaPacks::class)->active());
    }

    public function test_a_change_of_the_switch_is_seen_at_once(): void
    {
        foreach ([false, true, false] as $on) {
            $this->samplePack($on);
            $this->assertSame($on ? SampleAnswer::class : null, LindaToolRegistry::classFor(LindaIntent::SavingsMaturities));
            $this->assertCount($on ? 19 : 18, LindaToolRegistry::classes());
        }
    }

    public function test_a_reserved_topic_without_a_tool_is_nowhere(): void
    {
        foreach (self::RESERVED as $intent) {
            $this->assertTrue($intent->isReserved());
            $this->assertNull($intent->module());
            $this->assertFalse($intent->takesPeriod());
            $this->assertNotContains($intent, LindaIntent::offered());
            $this->assertNotContains($intent, LindaToolRegistry::openQuestionTopics());
            $this->assertNull(LindaIntent::known($intent->value));
            $this->assertStringNotContainsString($intent->value, LindaPrompt::system().json_encode(LindaPrompt::schema()));
        }

        // From the conversation the panel sends back, it reads as unknown.
        $history = LindaHistory::from([
            ['role' => 'user', 'content' => 'Field visits next month'],
            ['role' => 'assistant', 'content' => '', 'intent' => 'savings_maturities'],
        ], 5);
        $this->assertNull($history->previousIntent);
        $this->assertNull($history->earlier[0]['intent']);
        $this->assertSame([], (new LindaModelRequest('how about last month?', ['savings_maturities'], 'claude-haiku-5-5'))->topics);
    }

    public function test_every_other_topic_is_never_reserved(): void
    {
        $reserved = array_filter(LindaIntent::cases(), fn (LindaIntent $intent) => $intent->isReserved());

        $this->assertSame(self::RESERVED, array_values($reserved));
        $this->assertSame(LindaIntent::OpenQuestion, LindaIntent::known('open_question'));
        $this->assertNull(LindaIntent::known('make_coffee'));
    }

    public function test_a_topic_is_offered_and_open_only_while_its_pack_is_on(): void
    {
        $this->samplePack();

        $this->assertFalse(LindaIntent::SavingsMaturities->isReserved());
        $this->assertSame('savings', LindaIntent::SavingsMaturities->module());
        $this->assertContains(LindaIntent::SavingsMaturities, LindaIntent::offered());
        $this->assertNotContains(LindaIntent::LoanApplications, LindaIntent::offered());
        $this->assertContains(LindaIntent::SavingsMaturities, LindaToolRegistry::openQuestionTopics());
    }

    /** @return array<string, array{string, string, string, ?string}> question, from, to, branch */
    public static function questions(): array
    {
        return [
            'en' => ['How many field visits were planned last month?', '2026-10-01', '2026-10-31', null],
            'en, no period' => ['Show the field visits', '2026-11-01', '2026-11-17', null],
            'en, a branch' => ['Field visits in Main branch last week', '2026-11-09', '2026-11-15', 'main'],
            'tl' => ['Ilan ang bisita sa field noong isang buwan?', '2026-10-01', '2026-10-31', null],
            'ceb' => ['Pila ang duaw sa field niaging semana?', '2026-11-09', '2026-11-15', null],
        ];
    }

    #[DataProvider('questions')]
    public function test_the_matcher_and_the_model_path_read_the_same(string $question, string $from, string $to, ?string $branch): void
    {
        $this->samplePack(false);
        $this->assertNull(LindaMatcher::match($question));

        $this->samplePack();
        $match = LindaMatcher::match($question);
        $this->assertSame(LindaIntent::SavingsMaturities, $match?->intent);
        $this->assertSame([$from, $to, $branch], [$match->period?->from->toDateString(), $match->period?->to->toDateString(), $match->branchName]);

        $understood = (new FakeModel)->understand(new LindaModelRequest($question, [], 'claude-haiku-5-5'));
        $this->assertSame(LindaIntent::SavingsMaturities, $understood->intent);
        $this->assertSame($branch, $understood->branchName);
        $this->assertFalse($understood->periodUnclear);
        $this->assertNull($understood->periodRefused);

        if ($understood->period !== null) {
            $this->assertSame([$from, $to], [$understood->period->from->toDateString(), $understood->period->to->toDateString()]);
        }
    }

    public function test_two_topics_and_a_ranking_go_to_the_model(): void
    {
        $this->samplePack();

        $this->assertNull(LindaMatcher::match('field visits and collections this month'));
        $this->assertNull(LindaMatcher::match('Which branch has the most field visits?'));
        $this->assertSame([LindaIntent::SavingsMaturities], LindaMatcher::subjectsIn('Why are field visits so slow?'));
    }

    public function test_the_help_lists_name_a_tool_only_while_its_pack_is_on_and_shown(): void
    {
        $lists = [LindaWording::capabilities(...), LindaWording::unmatched(...), LindaWording::unsupported(...), LindaWording::notYet(...)];

        $this->samplePack(false);
        foreach ($lists as $list) {
            $this->assertStringNotContainsString('field visits', $list());
        }

        $this->samplePack();
        foreach ($lists as $list) {
            $this->assertStringContainsString('field visits', $list());
            $this->assertStringNotContainsString('field visits', $list(['savings']));
        }
    }

    public function test_the_sample_adds_only_its_own_lines_to_what_the_provider_is_sent(): void
    {
        config()->set('linda.open_questions', false);
        $this->samplePack(false);
        [$system, $schema] = self::sent();
        $this->samplePack();
        [$systemOn, $schemaOn] = self::sent();

        $this->assertSame(self::frozen('system-sample-pack.txt'), $systemOn);
        $this->assertSame(self::frozen('schema-sample-pack.json'), $schemaOn);

        // Nothing is taken out or changed: only lines are added.
        $this->assertSame([], array_diff(explode("\n", $system), explode("\n", $systemOn)));
        $this->assertCount(1, array_diff(explode("\n", $systemOn), explode("\n", $system)));
        $this->assertStringNotContainsString('visits', $system.$schema);

        $format = json_decode($schema, true);
        $formatOn = json_decode($schemaOn, true);
        $this->assertSame(['savings_maturities'], array_values(array_diff($formatOn['properties']['intent']['enum'], $format['properties']['intent']['enum'])));
        unset($formatOn['properties']['intent'], $format['properties']['intent']);
        $this->assertSame($format, $formatOn);
    }

    /** @return array{string, string} the instructions and the answer format, as the stored copies hold them */
    private static function sent(): array
    {
        return [LindaPrompt::system()."\n", json_encode(LindaPrompt::schema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n"];
    }

    private static function frozen(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/linda/sample-pack/'.$file);
    }
}
