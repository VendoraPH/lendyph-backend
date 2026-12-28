<?php

namespace Tests\Unit\Linda;

use App\Services\Linda\LindaPeriod;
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
        ];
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
