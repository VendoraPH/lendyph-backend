<?php

namespace Tests\Unit\Linda;

use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaMatcher;
use App\Services\Linda\LindaPeriod;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Calendar quarters as Linda periods (Final QA, 2026-11-29): Q1 to Q4 and
 * their ordinals in English, Tagalog and Bisaya, with or without a year, "this
 * quarter" and "last quarter", worked out on the Manila date. A quarter
 * without a year is the latest one that has started, and the current one
 * runs to today.
 */
class LindaPeriodQuarterTest extends LindaTestCase
{
    /**
     * Sunday 2026-11-29 in Manila, the day of the Final QA.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function quartersOnNovember29(): array
    {
        return [
            'q3' => ['q3', '2026-07-01', '2026-09-30'],
            'Q3 2026' => ['Q3 2026', '2026-07-01', '2026-09-30'],
            'q3 of 2026' => ['q3 of 2026', '2026-07-01', '2026-09-30'],
            '2026 Q3' => ['2026 Q3', '2026-07-01', '2026-09-30'],
            'quarter 3' => ['quarter 3', '2026-07-01', '2026-09-30'],
            'third quarter' => ['third quarter', '2026-07-01', '2026-09-30'],
            '3rd quarter of 2026' => ['3rd quarter of 2026', '2026-07-01', '2026-09-30'],
            'the third quarter of the year 2026' => ['the third quarter of the year 2026', '2026-07-01', '2026-09-30'],
            'q1' => ['Q1', '2026-01-01', '2026-03-31'],
            'first quarter 2025' => ['first quarter 2025', '2025-01-01', '2025-03-31'],
            'second quarter' => ['second quarter', '2026-04-01', '2026-06-30'],
            'q4 runs to today' => ['Q4', '2026-10-01', '2026-11-29'],
            'fourth quarter of 2025' => ['fourth quarter of 2025', '2025-10-01', '2025-12-31'],
            // Tagalog.
            'unang quarter' => ['unang quarter', '2026-01-01', '2026-03-31'],
            'ikalawang quarter ng 2026' => ['ikalawang quarter ng 2026', '2026-04-01', '2026-06-30'],
            'ikatlong quarter' => ['ikatlong quarter', '2026-07-01', '2026-09-30'],
            'noong ikatlong quarter' => ['noong ikatlong quarter', '2026-07-01', '2026-09-30'],
            'ikaapat na quarter ng 2025' => ['ikaapat na quarter ng 2025', '2025-10-01', '2025-12-31'],
            'huling quarter is the fourth' => ['huling quarter', '2026-10-01', '2026-11-29'],
            // Bisaya.
            'ikaduhang quarter' => ['ikaduhang quarter', '2026-04-01', '2026-06-30'],
            'ikatulo nga quarter sa 2025' => ['ikatulo nga quarter sa 2025', '2025-07-01', '2025-09-30'],
            'sa ikatulong quarter' => ['sa ikatulong quarter', '2026-07-01', '2026-09-30'],
            'ikaupat nga quarter' => ['ikaupat nga quarter', '2026-10-01', '2026-11-29'],
            'katapusang quarter is the fourth' => ['katapusang quarter sa tuig 2025', '2025-10-01', '2025-12-31'],
        ];
    }

    #[DataProvider('quartersOnNovember29')]
    public function test_quarters_are_manila_calendar_quarters(string $phrase, string $from, string $to): void
    {
        foreach (['2026-11-29 00:30', '2026-11-29 23:30'] as $now) {
            $this->atManila($now);

            $period = LindaPeriod::parse($phrase);
            $this->assertNotNull($period, "{$phrase} at {$now}");
            $this->assertSame(['from' => $from, 'to' => $to], ['from' => $period->from->toDateString(), 'to' => $period->to->toDateString()], "{$phrase} at {$now}");
            $this->assertNull($period->key);
        }
    }

    public function test_a_finished_quarter_reads_its_dates(): void
    {
        $this->atManila('2026-11-29 10:00');

        $this->assertSame('July 1 to September 30, 2026', LindaPeriod::parse('Q3 2026')?->label);
        $this->assertSame('October 1 to November 29, 2026', LindaPeriod::parse('Q4 2026')?->label);
    }

    public function test_this_and_last_quarter(): void
    {
        $this->atManila('2026-11-29 10:00');

        foreach (['this quarter', 'ngayong quarter', 'karong quarter'] as $phrase) {
            $this->assertSame(['from' => '2026-10-01', 'to' => '2026-11-29', 'label' => 'October 1 to November 29, 2026', 'key' => 'this_quarter'], LindaPeriod::parse($phrase)?->toArray(), $phrase);
        }

        foreach (['last quarter', 'previous quarter', 'nakaraang quarter', 'noong nakaraang quarter', 'niaging quarter', 'sa miaging quarter'] as $phrase) {
            $this->assertSame(['from' => '2026-07-01', 'to' => '2026-09-30', 'label' => 'July 1 to September 30, 2026', 'key' => 'last_quarter'], LindaPeriod::parse($phrase)?->toArray(), $phrase);
        }

        $this->assertSame(LindaPeriod::parse('last quarter')?->toArray(), LindaPeriod::named('last_quarter')->toArray());
        $this->assertContains('last_quarter', LindaPeriod::KEYS);
    }

    public function test_early_in_the_year_a_quarter_without_a_year_reaches_back(): void
    {
        $this->atManila('2026-02-10 00:30');

        $this->assertSame(['2025-07-01', '2025-09-30'], $this->dates(LindaPeriod::parse('Q3')));
        $this->assertSame(['2026-01-01', '2026-02-10'], $this->dates(LindaPeriod::parse('first quarter')));
        $this->assertSame(['2025-10-01', '2025-12-31'], $this->dates(LindaPeriod::parse('last quarter')));
        $this->assertSame(['2026-01-01', '2026-02-10'], $this->dates(LindaPeriod::parse('this quarter')));
    }

    public function test_a_quarter_that_has_not_started_is_refused_and_q5_is_no_quarter(): void
    {
        $this->atManila('2026-11-29 10:00');

        $this->assertSame(LindaPeriod::REFUSED_FUTURE, LindaPeriod::refusal('Q1 2027'));
        $this->assertNull(LindaPeriod::parse('Q1 2027'));
        $this->assertNull(LindaPeriod::parse('Q5'));
        $this->assertNull(LindaPeriod::parse('Q5 2026'));
        $this->assertNull(LindaPeriod::parse('fifth quarter'));
    }

    public function test_period_words_are_never_a_branch_name(): void
    {
        foreach (['q3', 'q5', '2026', 'quarter', 'buwan', 'bulan', 'november', 'september'] as $word) {
            $this->assertTrue(LindaPeriod::isPeriodWord($word), $word);
        }

        foreach (['main', 'tawi', 'cabadbaran', 'may'] as $word) {
            $this->assertFalse(LindaPeriod::isPeriodWord($word), $word);
        }
    }

    /**
     * @return array<string, array{string, LindaIntent, string, string}>
     */
    public static function quarterQuestions(): array
    {
        return [
            'en Q3 2026' => ['How much did we collect in Q3 2026?', LindaIntent::CollectionSummary, '2026-07-01', '2026-09-30'],
            'en third quarter' => ['How much did we release in the third quarter?', LindaIntent::DisbursementSummary, '2026-07-01', '2026-09-30'],
            'en last quarter' => ['What was our collection efficiency last quarter?', LindaIntent::CollectionEfficiency, '2026-07-01', '2026-09-30'],
            'tl ikatlong quarter' => ['Magkano ang nakolekta noong ikatlong quarter?', LindaIntent::CollectionSummary, '2026-07-01', '2026-09-30'],
            'tl nakaraang quarter' => ['Magkano ang nailabas noong nakaraang quarter?', LindaIntent::DisbursementSummary, '2026-07-01', '2026-09-30'],
            'ceb ikatulong quarter' => ['Pila ang nakolekta sa ikatulong quarter?', LindaIntent::CollectionSummary, '2026-07-01', '2026-09-30'],
            'ceb niaging quarter' => ['Pila ang gipagawas sa niaging quarter?', LindaIntent::DisbursementSummary, '2026-07-01', '2026-09-30'],
        ];
    }

    #[DataProvider('quarterQuestions')]
    public function test_the_matcher_reads_quarters_and_names_no_branch(string $question, LindaIntent $intent, string $from, string $to): void
    {
        $this->atManila('2026-11-29 10:00');

        $match = LindaMatcher::match($question);

        $this->assertNotNull($match, $question);
        $this->assertSame($intent, $match->intent, $question);
        $this->assertSame([$from, $to], $this->dates($match->period), $question);
        $this->assertNull($match->branchName, $question);
    }

    public function test_a_quarter_follows_up_the_previous_topic(): void
    {
        $this->atManila('2026-11-29 10:00');

        $match = LindaMatcher::match('What about Q3?', LindaIntent::DisbursementSummary);

        $this->assertNotNull($match);
        $this->assertSame(LindaIntent::DisbursementSummary, $match->intent);
        $this->assertTrue($match->followUp);
        $this->assertSame(['2026-07-01', '2026-09-30'], $this->dates($match->period));
    }

    public function test_a_period_linda_cannot_read_is_never_taken_as_a_branch(): void
    {
        $this->atManila('2026-11-29 10:00');

        foreach (['How much did we collect in Q5 2026?', 'How much did we collect in 2026?', 'Magkano ang nakolekta sa quarter?', 'collections in quarter 7'] as $question) {
            $this->assertNull(LindaMatcher::match($question)?->branchName, $question);
        }

        // A branch beside a quarter is still read.
        $match = LindaMatcher::match('How much did we collect in Q3 2026 in Tawi-tawi?');
        $this->assertSame('tawi tawi', $match?->branchName);
        $this->assertSame(['2026-07-01', '2026-09-30'], $this->dates($match?->period));
    }

    /** @return array{string, string}|null */
    private function dates(?LindaPeriod $period): ?array
    {
        return $period === null ? null : [$period->from->toDateString(), $period->to->toDateString()];
    }
}
