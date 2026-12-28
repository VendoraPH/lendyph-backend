<?php

namespace Tests\Unit\Linda;

use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaText;
use App\Services\Linda\LindaWording;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Periods still to come, read only when the caller asks for them (a tool that
 * takes them, LindaTool::$takesFuture). Every other reading stays as it was.
 */
class LindaFuturePeriodTest extends LindaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->atManila('2026-11-17 10:00');
    }

    /** @return array<string, array{string, string, string}> */
    public static function coming(): array
    {
        return [
            'en tomorrow' => ['tomorrow', '2026-11-18', '2026-11-18'],
            'tl tomorrow' => ['bukas', '2026-11-18', '2026-11-18'],
            'ceb tomorrow' => ['ugma', '2026-11-18', '2026-11-18'],
            'en next week, Monday to Sunday' => ['next week', '2026-11-23', '2026-11-29'],
            'tl next week' => ['sa susunod na linggo', '2026-11-23', '2026-11-29'],
            'ceb next week' => ['sunod semana', '2026-11-23', '2026-11-29'],
            'en next month' => ['next month', '2026-12-01', '2026-12-31'],
            'tl next month' => ['sa susunod na buwan', '2026-12-01', '2026-12-31'],
            'ceb next month' => ['sunod bulan', '2026-12-01', '2026-12-31'],
            'ceb next month with nga' => ['sa sunod nga bulan', '2026-12-01', '2026-12-31'],
            'en next quarter' => ['next quarter', '2027-01-01', '2027-03-31'],
            'tl next quarter' => ['susunod na quarter', '2027-01-01', '2027-03-31'],
            'en next year' => ['next year', '2027-01-01', '2027-12-31'],
            'tl next year' => ['susunod na taon', '2027-01-01', '2027-12-31'],
            'ceb next year' => ['sunod tuig', '2027-01-01', '2027-12-31'],
            'en the next 30 days, today included' => ['in the next 30 days', '2026-11-17', '2026-12-17'],
            'en within the next 1 day' => ['within the next 1 day', '2026-11-17', '2026-11-18'],
            'en next 366 days' => ['next 366 days', '2026-11-17', '2027-11-18'],
            'tl next 30 days' => ['sa susunod na 30 araw', '2026-11-17', '2026-12-17'],
            'ceb next 30 days' => ['sa sunod 30 ka adlaw', '2026-11-17', '2026-12-17'],
            // The current week, month, quarter and year run to their ends.
            'this week' => ['this week', '2026-11-16', '2026-11-22'],
            'this month' => ['karong bulana', '2026-11-01', '2026-11-30'],
            'this quarter' => ['this quarter', '2026-10-01', '2026-12-31'],
            'this year' => ['this year', '2026-01-01', '2026-12-31'],
            // With no year, the next one that hasn't ended.
            'the current month by name' => ['November', '2026-11-01', '2026-11-30'],
            'a month still to come' => ['Disyembre', '2026-12-01', '2026-12-31'],
            'a month that has ended' => ['October', '2027-10-01', '2027-10-31'],
            'a day still to come' => ['December 5', '2026-12-05', '2026-12-05'],
            'a day that has passed' => ['November 16', '2027-11-16', '2027-11-16'],
            'a quarter that has ended' => ['Q1', '2027-01-01', '2027-03-31'],
            'the current quarter' => ['Q4', '2026-10-01', '2026-12-31'],
            'a range' => ['December 1 to 15', '2026-12-01', '2026-12-15'],
            'a range over the new year' => ['December 20 to January 5', '2026-12-20', '2027-01-05'],
            'a range under way' => ['November 1 to 30', '2026-11-01', '2026-11-30'],
            // With a year, exactly what it says.
            'a month with its year' => ['October 2027', '2027-10-01', '2027-10-31'],
            'an earlier month with its year' => ['October 2026', '2026-10-01', '2026-10-31'],
            'one year ahead to the day' => ['November 17, 2027', '2027-11-17', '2027-11-17'],
            'ISO dates' => ['2026-12-01 to 2027-01-15', '2026-12-01', '2027-01-15'],
            'the past still reads' => ['last month', '2026-10-01', '2026-10-31'],
            "today's own date" => ['November 17', '2026-11-17', '2026-11-17'],
            // "To date" ends today, not at the period's end.
            'week to date' => ['week to date', '2026-11-16', '2026-11-17'],
            'month to date' => ['month to date', '2026-11-01', '2026-11-17'],
            'quarter to date' => ['quarter to date', '2026-10-01', '2026-11-17'],
            'year to date' => ['ytd', '2026-01-01', '2026-11-17'],
            // "By" a month is from today to that month's end.
            'by a coming month' => ['by March', '2026-11-17', '2027-03-31'],
            'by May' => ['by May', '2026-11-17', '2027-05-31'],
            'by the current month' => ['by November', '2026-11-17', '2026-11-30'],
            'by a month with its year' => ['by February 2027', '2026-11-17', '2027-02-28'],        ];
    }

    public function test_by_a_date_is_never_read_as_by_its_month(): void
    {
        foreach (['by March 5', 'by 5 March'] as $words) {
            $found = LindaPeriod::extract(LindaText::clean($words), true);
            $this->assertSame(['2027-03-05', '2027-03-05', 'by'], [$found['period']?->from->toDateString(), $found['period']?->to->toDateString(), $found['rest']], $words);
        }

        $this->assertSame(LindaPeriod::REFUSED_INVALID, LindaPeriod::refusal('by October 2026', true));
        $this->assertSame(LindaPeriod::REFUSED_TOO_FAR, LindaPeriod::refusal('by December 2027', true));
    }

    public function test_by_a_month_is_that_month_when_no_coming_period_is_asked_for(): void
    {
        $found = LindaPeriod::extract('by march');

        $this->assertSame(['2026-03-01', '2026-03-31', 'by'], [$found['period']?->from->toDateString(), $found['period']?->to->toDateString(), $found['rest']]);
    }

    /** @return array<string, array{string}> */
    public static function pastWithNoYear(): array
    {
        return [
            'en matured in a month' => ['matured in March'],
            'en matured in May' => ['matured in May'],
            'en last March' => ['last March'],
            'en what did' => ['what did we have in October'],
            'en matured on a date' => ['matured on November 16'],
            'en matured in a range' => ['matured from March 1 to 15'],
            'en matured in a quarter' => ['matured in Q1'],
            'en matured by a month' => ['matured by March'],
            'tl a month' => ['noong Marso'],
            'tl a date' => ['noong Marso 5'],
            'ceb a month' => ['niadtong Oktubre'],
        ];
    }

    #[DataProvider('pastWithNoYear')]
    public function test_past_words_with_no_year_are_left_unread_never_next_year(string $words): void
    {
        $clean = LindaText::clean($words);

        $this->assertSame(['period' => null, 'rest' => $clean, 'refused' => true, 'reason' => null], LindaPeriod::extract($clean, true));
        // A topic that takes no coming period reads them as before.
        $this->assertNotNull(LindaPeriod::extract($clean)['period']);
    }

    public function test_past_words_beside_a_period_that_says_which_one_still_read(): void
    {
        foreach (['matured last month' => '2026-10-01', 'matured in March 2026' => '2026-03-01', 'matured on 2026-03-05' => '2026-03-05', 'matured in Q1 2026' => '2026-01-01', 'matured this month' => '2026-11-01'] as $words => $from) {
            $this->assertSame($from, LindaPeriod::extract(LindaText::clean($words), true)['period']?->from->toDateString(), $words);
        }
    }

    public function test_dates_that_dont_work_get_words_that_fit_them_all(): void
    {
        foreach (['February 29', 'in the next 0 days', 'by October 2026'] as $words) {
            $this->assertSame(LindaPeriod::REFUSED_INVALID, LindaPeriod::refusal($words, true), $words);
        }

        $this->assertSame('I couldn\'t work out those dates. Please give the start and end dates.', LindaWording::periodRefused(LindaPeriod::REFUSED_INVALID, true));
    }

    #[DataProvider('coming')]
    public function test_a_coming_period_is_read_when_asked_for(string $words, string $from, string $to): void
    {
        $period = LindaPeriod::parse($words, true);

        $this->assertNotNull($period);
        $this->assertSame([$from, $to], array_slice(array_values($period->toArray()), 0, 2));
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'more than a year ahead' => ['November 18, 2027', LindaPeriod::REFUSED_TOO_FAR],
            'a month past the limit' => ['December 2027', LindaPeriod::REFUSED_TOO_FAR],
            'a range past the limit' => ['December 1, 2026 to December 1, 2027', LindaPeriod::REFUSED_TOO_FAR],
            '367 days' => ['in the next 367 days', LindaPeriod::REFUSED_TOO_FAR],
            'no days' => ['in the next 0 days', LindaPeriod::REFUSED_INVALID],
            'an impossible date' => ['February 30', LindaPeriod::REFUSED_INVALID],
            'over 10 years' => ['January 1, 2010 to December 1, 2026', LindaPeriod::REFUSED_TOO_LONG],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_period_out_of_reach_is_refused_with_its_reason(string $words, string $reason): void
    {
        $this->assertNull(LindaPeriod::parse($words, true));
        $this->assertSame($reason, LindaPeriod::refusal($words, true));
    }

    public function test_too_far_has_its_own_words(): void
    {
        $this->assertSame('I can only look up to one year ahead. Please ask about a nearer period.', LindaWording::periodRefused(LindaPeriod::REFUSED_TOO_FAR));
    }

    public function test_months_end_and_new_year_are_read_in_manila(): void
    {
        // 00:30 on January 31 in Manila is still January 30 in UTC.
        $this->atManila('2027-01-31 00:30');
        $this->assertSame(['2027-02-01', '2027-02-28'], array_slice(array_values(LindaPeriod::named('next_month', true)->toArray()), 0, 2));
        $this->assertSame('2027-02-01', LindaPeriod::parse('tomorrow', true)?->from->toDateString());
        $this->assertSame('2027-02-01', LindaPeriod::parse('next week', true)?->from->toDateString());
    }

    public function test_unless_asked_for_nothing_of_it_is_read(): void
    {
        foreach (['tomorrow', 'next week', 'next month', 'sunod bulan', 'in the next 30 days'] as $words) {
            $this->assertSame(['period' => null, 'rest' => $words, 'refused' => false, 'reason' => null], LindaPeriod::extract($words), $words);
        }

        $this->assertSame(LindaPeriod::REFUSED_FUTURE, LindaPeriod::refusal('December 5, 2026'));
        $this->assertSame('2026-11-17', LindaPeriod::parse('this month')?->to->toDateString());
        $this->assertSame('2025-12-01', LindaPeriod::parse('December')?->from->toDateString());
    }
}
