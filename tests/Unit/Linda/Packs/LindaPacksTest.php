<?php

namespace Tests\Unit\Linda\Packs;

use App\Services\Linda\LindaHistory;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaMatcher;
use App\Services\Linda\LindaWording;
use App\Services\Linda\Model\FakeModel;
use App\Services\Linda\Model\LindaModelRequest;
use App\Services\Linda\Model\LindaPrompt;
use App\Services\Linda\Model\LindaUnderstanding;
use App\Services\Linda\Model\LindaUsage;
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
        $this->assertSame(['loans', 'savings', 'payments', 'settings', 'guides', 'amla'], array_keys(app(LindaPacks::class)->all()));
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

    /** @return array<string, array{string, string, string, ?string, ?string}> question, from, to, branch, choice */
    public static function questions(): array
    {
        return [
            'en' => ['How many field visits are planned next month?', '2026-12-01', '2026-12-31', null, null],
            'en, no period' => ['Show the field visits', '2026-11-01', '2026-11-30', null, null],
            'en, a choice' => ['Field visits by date this week', '2026-11-16', '2026-11-22', null, 'date'],
            'en, a branch and a choice' => ['Field visits by method in Main branch in the next 30 days', '2026-11-17', '2026-12-17', 'main', 'method'],
            'en, a past period' => ['field visits last month', '2026-10-01', '2026-10-31', null, null],
            'en, two choices are none' => ['field visits by date and by method tomorrow', '2026-11-18', '2026-11-18', null, null],
            'tl' => ['Ilan ang bisita sa field sa susunod na buwan?', '2026-12-01', '2026-12-31', null, null],
            'tl, a choice' => ['Ilan ang bisita sa field bukas kada petsa?', '2026-11-18', '2026-11-18', null, 'date'],
            'ceb' => ['Pila ang duaw sa field sunod bulan?', '2026-12-01', '2026-12-31', null, null],
            'ceb, a choice' => ['Pila ang duaw sa field matag paagi karong semanaha?', '2026-11-16', '2026-11-22', null, 'method'],
        ];
    }

    #[DataProvider('questions')]
    public function test_the_matcher_and_the_model_path_read_the_same(string $question, string $from, string $to, ?string $branch, ?string $choice): void
    {
        $this->samplePack(false);
        $this->assertNull(LindaMatcher::match($question));

        $this->samplePack();
        $match = LindaMatcher::match($question);
        $this->assertSame(LindaIntent::SavingsMaturities, $match?->intent);
        $this->assertSame([$from, $to, $branch, $choice], [$match->period?->from->toDateString(), $match->period?->to->toDateString(), $match->branchName, $match->choice]);

        $understood = (new FakeModel)->understand(new LindaModelRequest($question, [], 'claude-haiku-5-5'));
        $this->assertSame(LindaIntent::SavingsMaturities, $understood->intent);
        $this->assertSame([$branch, $choice], [$understood->branchName, $understood->choice]);
        $this->assertFalse($understood->periodUnclear);
        $this->assertNull($understood->periodRefused);

        if ($understood->period !== null) {
            $this->assertSame([$from, $to], [$understood->period->from->toDateString(), $understood->period->to->toDateString()]);
        }
    }

    public function test_a_follow_up_may_bring_only_a_choice_or_a_coming_period(): void
    {
        $this->samplePack();
        $match = LindaMatcher::match('by method', LindaIntent::SavingsMaturities);
        $this->assertSame([LindaIntent::SavingsMaturities, true, 'method', null], [$match?->intent, $match?->followUp, $match?->choice, $match?->period]);

        $match = LindaMatcher::match('how about next month?', LindaIntent::SavingsMaturities);
        $this->assertSame([LindaIntent::SavingsMaturities, '2026-12-01'], [$match?->intent, $match?->period?->from->toDateString()]);

        // Neither means anything after a topic without them.
        $this->assertNull(LindaMatcher::match('by method', LindaIntent::CollectionSummary));
        $this->assertNull(LindaMatcher::match('how about next month?', LindaIntent::CollectionSummary));
    }

    /** @return array<string, array{string}> questions that hold a phrase or a word of the sample pack, each answered without it */
    public static function answeredBefore(): array
    {
        return array_map(fn (string $question): array => [$question], [
            'a branch ranking' => 'Pila ang total collections matag branch karong bulana?',
            'an officer ranking' => 'Magkano ang total collections bawat officer ngayong buwan?',
            'another topic of the same words' => 'Pila ang total collection rate karong bulana?',
            'a branch name with a word of a phrase' => 'collections in Santa Ana this month',
            'the same, as a follow-up' => 'how about Santa Ana branch?',
        ]);
    }

    #[DataProvider('answeredBefore')]
    public function test_a_pack_never_takes_away_an_answer_from_before(string $question): void
    {
        $this->samplePack(false);
        $before = LindaMatcher::match($question, LindaIntent::CollectionSummary);
        $this->assertNotNull($before);

        $this->samplePack();
        $this->assertEquals($before, LindaMatcher::match($question, LindaIntent::CollectionSummary));
    }

    public function test_the_longer_phrase_of_a_pack_still_wins_where_it_reads_the_whole_question(): void
    {
        $this->samplePack(false);
        $this->assertSame(LindaIntent::CollectionSummary, LindaMatcher::match('Pila ang total collections karong bulana?')?->intent);

        $this->samplePack();
        $this->assertSame(LindaIntent::SavingsMaturities, LindaMatcher::match('Pila ang total collections karong bulana?')?->intent);
    }

    public function test_a_packs_topic_with_unclear_dates_is_never_answered_by_an_older_topic(): void
    {
        $this->samplePack(false);
        $this->assertSame(LindaIntent::CollectionSummary, LindaMatcher::match('Pila ang total collections noong Marso 5?')?->intent);

        $this->samplePack();
        $this->assertNull(LindaMatcher::match('Pila ang total collections noong Marso 5?'));
    }

    public function test_two_topics_and_a_ranking_go_to_the_model(): void
    {
        $this->samplePack();

        $this->assertNull(LindaMatcher::match('field visits and collections this month'));
        $this->assertNull(LindaMatcher::match('Which branch has the most field visits?'));
        $this->assertSame([LindaIntent::SavingsMaturities], LindaMatcher::subjectsIn('Why are field visits so slow?'));
    }

    public function test_a_period_out_of_reach_is_never_answered_with_another_one(): void
    {
        $this->samplePack();
        $this->assertNull(LindaMatcher::match('field visits in December 2027'));

        $understood = $this->understood(LindaIntent::SavingsMaturities, 'December 2027');
        $this->assertNull($understood->period);
        $this->assertSame('too_far', $understood->periodRefused);
    }

    public function test_the_eighteen_read_future_words_as_before_with_a_future_tool_on(): void
    {
        foreach ([false, true] as $on) {
            $this->samplePack($on);

            $this->assertNull(LindaMatcher::match('collections next month'));
            $this->assertNull(LindaMatcher::match('collections December 1 to 5, 2026'));
            $this->assertSame('2026-11-17', LindaMatcher::match('collections this month')?->period?->to->toDateString());
            $this->assertTrue($this->understood(LindaIntent::CollectionSummary, 'next month')->periodUnclear);
            $this->assertSame('future', $this->understood(LindaIntent::CollectionSummary, 'December 5, 2026')->periodRefused);
        }
    }

    public function test_a_choice_outside_the_list_or_on_another_topic_is_dropped(): void
    {
        $this->samplePack();

        $this->assertSame('method', $this->understood(LindaIntent::SavingsMaturities, null, ' Method ')->choice);
        $this->assertNull($this->understood(LindaIntent::SavingsMaturities, null, 'none')->choice);
        $this->assertNull($this->understood(LindaIntent::SavingsMaturities, null, 'by member')->choice);
        $this->assertNull($this->understood(LindaIntent::CollectionSummary, null, 'method')->choice);

        // choose() is the answer's own gate, whatever it is handed.
        $chosen = fn (?string $choice): ?string => (fn (): ?string => $this->choice)->call((new SampleAnswer)->choose($choice));
        $this->assertSame('method', $chosen('method'));
        $this->assertNull($chosen('by member'));
        $this->assertNull($chosen(null));
    }

    public function test_by_a_month_runs_from_today_to_its_end_only_on_a_topic_that_takes_the_future(): void
    {
        $this->samplePack();
        $dates = function (string $question): array {
            $match = LindaMatcher::match($question);

            return [$match?->intent, $match?->period?->from->toDateString(), $match?->period?->to->toDateString()];
        };

        $this->assertSame([LindaIntent::SavingsMaturities, '2026-11-17', '2027-03-31'], $dates('How many field visits are planned by March?'));
        $this->assertSame([LindaIntent::SavingsMaturities, '2026-11-01', '2026-11-30'], $dates('field visits in November'));
        $this->assertSame([LindaIntent::CollectionSummary, '2026-03-01', '2026-03-31'], $dates('collections by March'));

        $understood = $this->understood(LindaIntent::SavingsMaturities, 'by March');
        $this->assertSame(['2026-11-17', '2027-03-31'], [$understood->period?->from->toDateString(), $understood->period?->to->toDateString()]);
    }

    public function test_past_words_with_no_year_go_to_the_model_and_are_never_dated_next_year(): void
    {
        $this->samplePack();

        foreach (['field visits noong Marso', 'field visits last March', 'What field visits did we do in May?'] as $question) {
            $this->assertNull(LindaMatcher::match($question), $question);

            // The model copies the month without the word that says it has passed.
            foreach (['March', null] as $words) {
                $this->assertTrue($this->understood(LindaIntent::SavingsMaturities, $words)->periodUnclearIn($question), $question);
                $this->assertFalse($this->understood(LindaIntent::CollectionSummary, $words)->periodUnclearIn($question), $question);
            }
        }

        $this->assertSame('2026-10-01', LindaMatcher::match('What field visits did we do last month?')?->period?->from->toDateString());
        $this->assertFalse($this->understood(LindaIntent::SavingsMaturities, 'March')->periodUnclearIn('field visits in March'));
        $this->assertTrue($this->understood(LindaIntent::SavingsMaturities, 'someday')->periodUnclearIn('field visits someday'));
        $this->assertSame('2026-03-05', LindaMatcher::match('collections noong Marso 5')?->period?->from->toDateString());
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
        $this->assertCount(2, array_diff(explode("\n", $systemOn), explode("\n", $system)));
        foreach (['tomorrow', 'choice', 'future', 'visits'] as $word) {
            $this->assertStringNotContainsString($word, $system.$schema);
        }

        $format = json_decode($schema, true);
        $formatOn = json_decode($schemaOn, true);
        $this->assertSame(['savings_maturities'], array_values(array_diff($formatOn['properties']['intent']['enum'], $format['properties']['intent']['enum'])));
        $this->assertSame(['choice'], array_values(array_diff($formatOn['required'], $format['required'])));
        $this->assertSame(['date', 'method', 'none'], $formatOn['properties']['choice']['enum']);
        unset($formatOn['properties']['choice'], $formatOn['properties']['intent'], $format['properties']['intent'], $formatOn['required'], $format['required']);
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

    private function understood(LindaIntent $intent, ?string $period, ?string $choice = null): LindaUnderstanding
    {
        return LindaUnderstanding::fromAnswer($intent, $period, null, false, new LindaUsage('claude-haiku-5-5', 1, 1), [], $choice);
    }
}
