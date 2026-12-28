<?php

namespace App\Services\Linda;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * A period a Linda question asks about: two Manila calendar dates, both
 * inclusive, with a label to show ("November 1 to 8, 2026") and, for a named
 * period, its key ("this_month").
 *
 * Also the parser that finds one in a question. It reads named periods in
 * English, Tagalog and Bisaya/Cebuano, month names (the latest one that has started; the
 * current month runs to today), calendar quarters (Q1 to Q4 and their
 * ordinals, with or without a year, read the same way), single dates, and
 * date ranges with or without a year. A future end is cut back to today. A
 * period that hasn't started, an impossible date and a span over 10 years
 * are refused.
 *
 * With $future on (a tool that says so, LindaTool::$takesFuture) it also
 * reads the periods still to come, up to one year ahead: "next month", "in
 * the next 30 days", a coming month or date. The current week, month,
 * quarter and year then run to their ends, "by March" runs from today to that
 * month's end, and one with no year is the next that hasn't ended, unless a
 * word says it has passed. Off, nothing of this is read.
 *
 * Every "today" is the Manila date (`config('app.timezone')`), never UTC's.
 */
final class LindaPeriod
{
    /** The named periods, in the order the plan lists them. */
    public const KEYS = ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year'];

    /** The longest span asked about, in years. */
    public const MAX_YEARS = 10;

    /** Why a period is refused: it hasn't started yet. */
    public const REFUSED_FUTURE = 'future';

    /** Why a period is refused: it spans more than self::MAX_YEARS years. */
    public const REFUSED_TOO_LONG = 'too_long';

    /** Why a period is refused: an impossible date, or an end before the start. */
    public const REFUSED_INVALID = 'invalid';

    /** Why a coming period is refused: it ends more than one year ahead. */
    public const REFUSED_TOO_FAR = 'too_far';

    /** The most days "in the next N days" may ask for. */
    private const MAX_NEXT_DAYS = 366;

    /**
     * Phrases for each period still to come, in cleaned text, read only with
     * $future on. A leading "sa" goes with them.
     *
     * @var array<string, list<string>>
     */
    private const NEXT_PHRASES = [
        'tomorrow' => ['tomorrow', 'bukas', 'ugma'],
        'next_week' => ['next week', 'susunod na linggo', 'susunod na week', 'sunod nga semana', 'sunod semana', 'sunod nga simana', 'sunod simana', 'sunod week'],
        'next_month' => ['next month', 'susunod na buwan', 'susunod na month', 'sunod nga bulan', 'sunod bulan', 'sunod month'],
        'next_quarter' => ['next quarter', 'susunod na quarter', 'sunod nga quarter', 'sunod quarter'],
        'next_year' => ['next year', 'susunod na taon', 'susunod na year', 'sunod nga tuig', 'sunod tuig', 'sunod year'],
    ];

    /**
     * Phrases for each named period, in cleaned text (LindaText::clean()):
     * English, Tagalog and Bisaya/Cebuano.
     *
     * @var array<string, list<string>>
     */
    private const NAMED_PHRASES = [
        'today' => [
            'today', 'ngayong araw na ito', 'ngayong araw', 'ngayon araw', 'as of today', 'as of now', 'right now', 'currently', 'now', 'ngayon',
            'karong adlawa', 'karong adlaw', 'karon nga adlaw', 'niining adlawa', 'kining adlawa', 'karon dayon', 'karon',
        ],
        'yesterday' => ['yesterday', 'kahapon', 'gahapon', 'kagahapon'],
        'this_week' => [
            'this week', 'week to date', 'ngayong linggong ito', 'ngayong linggo', 'ngayong week',
            'karong semanaha', 'karong semana', 'karon nga semana', 'kining semanaha', 'niining semanaha', 'karong simana', 'karong week',
        ],
        'last_week' => [
            'last week', 'previous week', 'noong nakaraang linggo', 'nakaraang linggo', 'noong isang linggo', 'nakaraang week',
            'sa niaging semana', 'sa miaging semana', 'niadtong niaging semana', 'niaging semana', 'miaging semana', 'niaging simana',
            'miaging simana', 'niaging week', 'miaging week',
        ],
        'this_month' => [
            'this month', 'month to date', 'ngayong buwang ito', 'ngayong buwan', 'ngayong month', 'buwang ito',
            'karong bulana', 'karong bulan', 'karon nga bulan', 'kining bulana', 'niining bulana', 'karong month',
        ],
        'last_month' => [
            'last month', 'previous month', 'noong nakaraang buwan', 'nakaraang buwan', 'noong isang buwan', 'nakaraang month',
            'sa niaging bulan', 'sa miaging bulan', 'niadtong niaging bulan', 'niaging bulan', 'miaging bulan', 'niaging month', 'miaging month',
        ],
        'this_quarter' => ['this quarter', 'quarter to date', 'ngayong quarter', 'karong quarter', 'kining quarter'],
        'last_quarter' => [
            'last quarter', 'previous quarter', 'noong nakaraang quarter', 'nakaraang quarter', 'noong isang quarter',
            'sa niaging quarter', 'sa miaging quarter', 'niadtong niaging quarter', 'niaging quarter', 'miaging quarter',
        ],
        'this_year' => [
            'this year', 'year to date', 'ytd', 'ngayong taong ito', 'ngayong taon', 'ngayong year',
            'karong tuiga', 'karong tuig', 'karon nga tuig', 'kining tuiga', 'niining tuiga', 'karong year',
        ],
    ];

    /**
     * Month names and abbreviations, English, Tagalog and Bisaya (which share
     * their Spanish month names), with common spellings. "May" is left out:
     * on its own it is Tagalog for "there is", so it is a month only where
     * the patterns below say so.
     *
     * @var array<string, int>
     */
    private const MONTHS = [
        'january' => 1, 'jan' => 1, 'enero' => 1,
        'february' => 2, 'feb' => 2, 'pebrero' => 2, 'febrero' => 2,
        'march' => 3, 'mar' => 3, 'marso' => 3,
        'april' => 4, 'apr' => 4, 'abril' => 4,
        'mayo' => 5,
        'june' => 6, 'jun' => 6, 'hunyo' => 6,
        'july' => 7, 'jul' => 7, 'hulyo' => 7,
        'august' => 8, 'aug' => 8, 'agosto' => 8, 'agusto' => 8,
        'september' => 9, 'sept' => 9, 'sep' => 9, 'setyembre' => 9, 'septiyembre' => 9, 'septyembre' => 9, 'setiyembre' => 9,
        'october' => 10, 'oct' => 10, 'oktubre' => 10, 'oktobre' => 10,
        'november' => 11, 'nov' => 11, 'nobyembre' => 11, 'nobiyembre' => 11,
        'december' => 12, 'dec' => 12, 'disyembre' => 12, 'disiyembre' => 12,
    ];

    /**
     * Ordinal words for a quarter, in cleaned text: English, Tagalog and
     * Bisaya. "Huling" and "katapusang" quarter are the year's last (Q4); the
     * quarter before this one is "last quarter" (self::NAMED_PHRASES).
     *
     * @var array<string, int>
     */
    private const QUARTER_ORDINALS = [
        'first' => 1, '1st' => 1, 'unang' => 1, 'una nga' => 1, 'una na' => 1,
        'second' => 2, '2nd' => 2, 'ikalawang' => 2, 'ikalawa na' => 2, 'ikaduhang' => 2, 'ikaduha nga' => 2,
        'third' => 3, '3rd' => 3, 'ikatlong' => 3, 'ikatlo na' => 3, 'ikatulong' => 3, 'ikatulo nga' => 3,
        'fourth' => 4, '4th' => 4, 'ikaapat na' => 4, 'ikaapat nga' => 4, 'ikaupat nga' => 4, 'ikaupat na' => 4,
        'huling' => 4, 'katapusang' => 4, 'katapusan nga' => 4,
    ];

    /**
     * Words that only ever name a period, never a branch: the matcher never
     * reads them as part of a branch's name (LindaMatcher::takeBranch()).
     */
    private const PERIOD_WORDS = [
        'day', 'days', 'week', 'weeks', 'month', 'months', 'quarter', 'quarters', 'quarterly', 'year', 'years', 'ytd',
        'araw', 'linggo', 'buwan', 'taon', 'adlaw', 'semana', 'simana', 'bulan', 'tuig',
    ];

    /** Words that say a period has passed, so with $future on its month is never read as the next one. */
    private const PAST_WORDS = ['matured', 'last', 'did', 'was', 'were', 'noong', 'nung', 'niadtong', 'sadtong'];

    private function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
        public readonly string $label,
        public readonly ?string $key = null,
    ) {}

    /** The timezone every Linda date is read in. */
    public static function timezone(): string
    {
        return (string) config('app.timezone');
    }

    /** Today's date in Manila, at midnight. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    /**
     * A named period, as of today; with $future, a self::NEXT_PHRASES key too.
     *
     * @throws InvalidArgumentException for a key it doesn't know
     */
    public static function named(string $key, bool $future = false): self
    {
        $today = self::today();

        [$from, $to] = ($future ? self::coming($key, $today) : null) ?? match ($key) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'this_week' => [$today->startOfWeek(CarbonInterface::MONDAY), $today],
            'last_week' => [
                $today->startOfWeek(CarbonInterface::MONDAY)->subWeek(),
                $today->startOfWeek(CarbonInterface::MONDAY)->subDay(),
            ],
            'this_month' => [$today->startOfMonth(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            'this_quarter' => [$today->startOfQuarter(), $today],
            'last_quarter' => [
                $today->startOfQuarter()->subMonthsNoOverflow(3),
                $today->startOfQuarter()->subDay(),
            ],
            'this_year' => [$today->startOfYear(), $today],
            default => throw new InvalidArgumentException("Unknown Linda period [{$key}]."),
        };

        return new self($from, $to, self::label($from, $to), $key);
    }

    /**
     * The periods $future reads differently: the coming ones, and the current
     * ones to their ends.
     *
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    private static function coming(string $key, CarbonImmutable $today): ?array
    {
        $week = $today->startOfWeek(CarbonInterface::MONDAY);
        $month = $today->startOfMonth();
        $quarter = $today->startOfQuarter();
        $year = $today->startOfYear();

        return match ($key) {
            'tomorrow' => [$today->addDay(), $today->addDay()],
            'this_week' => [$week, $week->addDays(6)],
            'next_week' => [$week->addDays(7), $week->addDays(13)],
            'this_month' => [$month, $month->addMonth()->subDay()],
            'next_month' => [$month->addMonth(), $month->addMonths(2)->subDay()],
            'this_quarter' => [$quarter, $quarter->addMonths(3)->subDay()],
            'next_quarter' => [$quarter->addMonths(3), $quarter->addMonths(6)->subDay()],
            'this_year' => [$year, $year->addYear()->subDay()],
            'next_year' => [$year->addYear(), $year->addYears(2)->subDay()],
            default => null,
        };
    }

    /** "In the next N days": today and the N days after it. */
    private static function nextDays(int $days): self|string
    {
        if ($days < 1 || $days > self::MAX_NEXT_DAYS) {
            return $days < 1 ? self::REFUSED_INVALID : self::REFUSED_TOO_FAR;
        }

        $today = self::today();

        return new self($today, $today->addDays($days), self::label($today, $today->addDays($days)));
    }

    /**
     * The period between two calendar dates, both inclusive. Only the dates
     * are read, not the times or timezones they carry.
     *
     * An end after today is cut back to today. Null when the start is after
     * the end, the period hasn't started yet, or it spans more than
     * self::MAX_YEARS years.
     */
    public static function between(CarbonInterface $from, CarbonInterface $to): ?self
    {
        $period = self::checked($from, $to);

        return $period instanceof self ? $period : null;
    }

    /**
     * The period a whole text names ("last month", "November 1 to 8, 2026"),
     * or null when the text is anything more or less than one period, or the
     * period is refused.
     */
    public static function parse(string $text, bool $future = false): ?self
    {
        $found = self::extract(LindaText::clean($text), $future);

        return $found['rest'] === '' && ! $found['refused'] ? $found['period'] : null;
    }

    /**
     * Why the period a whole text names is refused (self::REFUSED_*), or null
     * when the text names no period, more than one, or one that is accepted.
     */
    public static function refusal(string $text, bool $future = false): ?string
    {
        $found = self::extract(LindaText::clean($text), $future);

        return $found['rest'] === '' ? $found['reason'] : null;
    }

    /**
     * Find one period in a cleaned question (LindaText::clean()).
     *
     * `rest` is the question with the period's words taken out. `refused` is
     * true when the question names a period that can't be answered (not
     * started yet, impossible, or over 10 years); `period` is then null and
     * `reason` says why (self::REFUSED_*). With $future, a month or date with
     * no year beside a word for the past is refused with no reason, and `rest`
     * keeps its words: which year is meant can't be told.
     *
     * @return array{period: ?self, rest: string, refused: bool, reason: ?string}
     */
    public static function extract(string $clean, bool $future = false): array
    {
        foreach (self::patterns($future) as [$pattern, $resolve]) {
            if (preg_match($pattern, $clean, $found, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $groups = [];
            foreach ($found as $name => [$value, $offset]) {
                if (is_string($name) && $offset !== -1 && $value !== '') {
                    $groups[$name] = $value;
                }
            }

            $rest = trim(preg_replace('/\s+/', ' ', substr_replace($clean, ' ', $found[0][1], strlen($found[0][0]))) ?? '');

            if ($future && self::namesNoYear($groups) && array_intersect(self::PAST_WORDS, LindaText::words($clean)) !== []) {
                return ['period' => null, 'rest' => $clean, 'refused' => true, 'reason' => null];
            }

            $period = $resolve($groups);

            return $period instanceof self
                ? ['period' => $period, 'rest' => $rest, 'refused' => false, 'reason' => null]
                : ['period' => null, 'rest' => $rest, 'refused' => true, 'reason' => $period];
        }

        return ['period' => null, 'rest' => $clean, 'refused' => false, 'reason' => null];
    }

    /**
     * Whether a pattern's groups are a month, date or quarter with no year.
     *
     * @param  array<string, string>  $groups
     */
    private static function namesNoYear(array $groups): bool
    {
        return array_intersect_key($groups, array_flip(['y', 'y0', 'y1', 'y2', 'iso1', 'named', 'n1', 'n2', 'n3'])) === [];
    }

    /**
     * @return array{from: string, to: string, label: string, key: ?string}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'label' => $this->label,
            'key' => $this->key,
        ];
    }

    /**
     * Whether a cleaned word can only be part of a period: a period noun
     * ("quarter", "buwan"), a month name, a quarter ("q3") or a year
     * ("2026"). "May" is left out, as in self::MONTHS.
     */
    public static function isPeriodWord(string $word): bool
    {
        return in_array($word, self::PERIOD_WORDS, true)
            || isset(self::MONTHS[$word])
            || preg_match('/^(?:q\d+|\d{4})$/', $word) === 1;
    }

    /**
     * Each pattern with the function that turns its named groups into a
     * period. The first pattern found anywhere in the question wins, so
     * ranges come before single dates, and dates before bare month names.
     *
     * @return list<array{string, callable(array<string, string>): (self|string)}>
     */
    private static function patterns(bool $future): array
    {
        $month = '(?:'.implode('|', array_keys(self::MONTHS)).'|may)';
        $bareMonth = '(?:'.implode('|', array_keys(self::MONTHS)).')';
        $day = '\d{1,2}(?:st|nd|rd|th)?(?!\d)';
        $year = '\d{4}(?!\d)';
        $iso = '\d{4}-\d{2}-\d{2}';
        $from = '(?:(?<between>between|taliwala(?:\s+sa)?)\s+|(?:from|mula|simula|gikan|sukad)\s+(?:sa\s+|noong\s+|niadtong\s+)?)?';
        $to = '\s+(?:(?<and>and|at|ug|og)|to|until|till|through|thru|hanggang(?:\s+sa)?|hangtod(?:\s+sa)?|hantod(?:\s+sa)?|kutob(?:\s+sa)?)\s+';
        $on = '(?:on\s+|noong\s+|niadtong\s+|sadtong\s+|sa\s+)?';
        $edge = fn (string $body): string => '/(?<![\pL\pN])'.$body.'(?![\pL\pN])/u';

        $range = fn (array $g): self|string => self::rangeOrNull($g, fn () => self::range(
            self::monthNumber($g['m1'] ?? $g['m2']), (int) $g['d1'], isset($g['y1']) ? (int) $g['y1'] : null,
            self::monthNumber($g['m2'] ?? $g['m1']), (int) $g['d2'], isset($g['y2']) ? (int) $g['y2'] : null, $future,
        ));

        // A quarter: "q3", "q3 2026", "2026 q3", "quarter 3", "third quarter
        // of 2026", "ikatlong quarter ng 2026", "ikatulong quarter sa 2026".
        $ordinals = self::QUARTER_ORDINALS;
        uksort($ordinals, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $ordinal = implode('|', array_map(fn (string $word) => preg_quote($word, '/'), array_keys($ordinals)));
        $ofYear = "(?:\s+(?:of\s+|ng\s+|sa\s+|in\s+)?(?:(?:the\s+)?year\s+|taong\s+|tuig\s+)?(?<y>{$year}))?";
        $quarter = fn (array $g): self|string => self::quarter(
            (int) ($g['qa'] ?? $g['qb'] ?? $g['qc'] ?? $ordinals[$g['ord']]),
            isset($g['y0']) || isset($g['y']) ? (int) ($g['y0'] ?? $g['y']) : null, $future,
        );

        $named = [];
        foreach ($future ? self::NAMED_PHRASES + self::NEXT_PHRASES : self::NAMED_PHRASES as $key => $phrases) {
            foreach ($phrases as $phrase) {
                $named[$phrase] = $key;
            }
        }
        uksort($named, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $sa = $future ? '(?:sa\s+)?' : '';

        return [
            ...($future ? [[
                $edge('(?:(?:(?:in|within|over|for)\s+)?(?:the\s+)?next\s+(?<n1>\d+)\s+days?|(?:sa\s+)?(?:susunod\s+na\s+(?<n2>\d+)\s+(?:na\s+)?araw|sunod\s+(?:nga\s+)?(?<n3>\d+)\s+(?:ka\s+)?adlaw))'),
                fn (array $g): self|string => self::nextDays((int) ($g['n1'] ?? $g['n2'] ?? $g['n3'])),
            ]] : []),
            [
                $edge($from."(?<iso1>{$iso}){$to}(?<iso2>{$iso})"),
                fn (array $g): self|string => self::rangeOrNull($g, fn () => self::isoRange($g['iso1'], $g['iso2'], $future)),
            ],
            [
                $edge($from."(?<m1>{$month})\s+(?<d1>{$day})(?:\s+(?<y1>{$year}))?{$to}(?:(?<m2>{$month})\s+)?(?<d2>{$day})(?:\s+(?<y2>{$year}))?"),
                $range,
            ],
            [
                $edge($from."(?<d1>{$day})(?:\s+(?<m1>{$month}))?(?:\s+(?<y1>{$year}))?{$to}(?<d2>{$day})\s+(?<m2>{$month})(?:\s+(?<y2>{$year}))?"),
                $range,
            ],
            [
                $edge("{$on}(?<iso1>{$iso})"),
                fn (array $g): self|string => self::isoRange($g['iso1'], $g['iso1'], $future),
            ],
            [
                $edge("{$on}(?<m1>{$month})\s+(?<d1>{$day})(?:\s+(?<y1>{$year}))?"),
                fn (array $g): self|string => self::singleDay(self::monthNumber($g['m1']), (int) $g['d1'], isset($g['y1']) ? (int) $g['y1'] : null, $future),
            ],
            [
                $edge("{$on}(?<d1>{$day})\s+(?<m1>{$month})(?:\s+(?<y1>{$year}))?"),
                fn (array $g): self|string => self::singleDay(self::monthNumber($g['m1']), (int) $g['d1'], isset($g['y1']) ? (int) $g['y1'] : null, $future),
            ],
            // "By March 5" is that day, read above; "by March" runs to its end.
            ...($future ? [[
                $edge("by\s+(?<m1>{$month})(?:\s+(?<y1>{$year}))?"),
                fn (array $g): self|string => self::byMonth(self::monthNumber($g['m1']), isset($g['y1']) ? (int) $g['y1'] : null),
            ]] : []),
            [
                $edge("(?<m1>{$month})\s+(?<y1>{$year})"),
                fn (array $g): self|string => self::month(self::monthNumber($g['m1']), (int) $g['y1'], $future),
            ],
            [
                $edge("{$on}(?:(?<y0>{$year})\s+q(?<qa>[1-4])|(?:the\s+)?(?:q(?<qb>[1-4])|quarter\s+(?<qc>[1-4])|(?<ord>{$ordinal})\s+quarter){$ofYear})"),
                $quarter,
            ],
            [
                $edge($sa.'(?<named>'.implode('|', array_map(fn (string $phrase) => preg_quote($phrase, '/'), array_keys($named))).')'),
                // "Month to date" ends today, whatever $future.
                fn (array $g): self|string => self::named($named[$g['named']], $future && preg_match('/to date$|^ytd$/', $g['named']) !== 1),
            ],
            [
                $edge("(?:(?:in|noong|nung|during|niadtong)\s+(?<m1>may)|(?<m2>{$bareMonth}))"),
                fn (array $g): self|string => self::month(self::monthNumber($g['m1'] ?? $g['m2']), null, $future),
            ],
        ];
    }

    /**
     * "and" joins a range only after "between": "between 1 and 15 October".
     *
     * @param  array<string, string>  $groups
     * @param  callable(): (self|string)  $build
     */
    private static function rangeOrNull(array $groups, callable $build): self|string
    {
        if (isset($groups['and']) && ! isset($groups['between'])) {
            return self::REFUSED_INVALID;
        }

        return $build();
    }

    private static function monthNumber(string $name): int
    {
        return $name === 'may' ? 5 : self::MONTHS[$name];
    }

    /**
     * A range written with month names. A missing year is taken from the
     * other end, or else is the latest year in which the start has come. An
     * end in an earlier month runs into the next year ("December 20 to
     * January 5"); an earlier day in the same month is reversed and refused.
     */
    private static function range(int $fromMonth, int $fromDay, ?int $fromYear, int $toMonth, int $toDay, ?int $toYear, bool $future): self|string
    {
        $endsBeforeStart = $toMonth < $fromMonth;

        if ($toMonth === $fromMonth && $toDay < $fromDay && ($fromYear === null || $toYear === null)) {
            return self::REFUSED_INVALID;
        }

        if ($fromYear === null && $toYear === null) {
            $fromYear = $future ? self::comingYear($toMonth, $toDay) - ($endsBeforeStart ? 1 : 0) : self::latestStartedYear($fromMonth, $fromDay);
        }

        if ($fromYear === null) {
            $fromYear = $endsBeforeStart ? $toYear - 1 : $toYear;
        }

        $toYear ??= $endsBeforeStart ? $fromYear + 1 : $fromYear;

        $from = self::date($fromYear, $fromMonth, $fromDay);
        $to = self::date($toYear, $toMonth, $toDay);

        return $from === null || $to === null ? self::REFUSED_INVALID : self::checked($from, $to, $future);
    }

    private static function isoRange(string $from, string $to, bool $future): self|string
    {
        $fromDate = self::date(...array_map('intval', explode('-', $from)));
        $toDate = self::date(...array_map('intval', explode('-', $to)));

        return $fromDate === null || $toDate === null ? self::REFUSED_INVALID : self::checked($fromDate, $toDate, $future);
    }

    private static function singleDay(int $month, int $day, ?int $year, bool $future): self|string
    {
        $date = self::date($year ?? ($future ? self::comingYear($month, $day) : self::latestStartedYear($month, $day)), $month, $day);

        return $date === null ? self::REFUSED_INVALID : self::checked($date, $date, $future);
    }

    /**
     * A whole month. Without a year it is the latest one that has started,
     * and the current month runs to today.
     */
    private static function month(int $month, ?int $year, bool $future): self|string
    {
        $from = self::date($year ?? ($future ? self::comingYear($month, 31) : self::latestStartedYear($month, 1)), $month, 1);

        return $from === null ? self::REFUSED_INVALID : self::checked($from, $from->endOfMonth(), $future);
    }

    /** "By March", read only with $future: today to the end of that month, the next one when it has no year. */
    private static function byMonth(int $month, ?int $year): self|string
    {
        $first = self::date($year ?? self::comingYear($month, 31), $month, 1);

        return $first === null ? self::REFUSED_INVALID : self::checked(self::today(), $first->endOfMonth(), true);
    }

    /**
     * A calendar quarter (1 to 4: January to March, …, October to December).
     * Without a year it is the latest one that has started, and the current
     * quarter runs to today.
     */
    private static function quarter(int $quarter, ?int $year, bool $future): self|string
    {
        $firstMonth = ($quarter - 1) * 3 + 1;
        $from = self::date($year ?? ($future ? self::comingYear($firstMonth + 2, 31) : self::latestStartedYear($firstMonth, 1)), $firstMonth, 1);

        return $from === null ? self::REFUSED_INVALID : self::checked($from, $from->addMonthsNoOverflow(2)->endOfMonth(), $future);
    }

    /**
     * The period between two calendar dates (see self::between()), or why it
     * is refused (self::REFUSED_*).
     */
    private static function checked(CarbonInterface $from, CarbonInterface $to, bool $future = false): self|string
    {
        $timezone = self::timezone();
        $today = self::today();
        $from = CarbonImmutable::parse($from->toDateString(), $timezone);
        $to = CarbonImmutable::parse($to->toDateString(), $timezone);

        if ($from->gt($to)) {
            return self::REFUSED_INVALID;
        }

        if ($future && $to->gt($today->addYearNoOverflow())) {
            return self::REFUSED_TOO_FAR;
        }

        if (! $future && $from->gt($today)) {
            return self::REFUSED_FUTURE;
        }

        if (! $future && $to->gt($today)) {
            $to = $today;
        }

        if ($to->gte($from->addYears(self::MAX_YEARS))) {
            return self::REFUSED_TOO_LONG;
        }

        return new self($from, $to, self::label($from, $to));
    }

    /** This year, unless that date is still to come, then last year. */
    private static function latestStartedYear(int $month, int $day): int
    {
        $today = self::today();
        $thisYear = $today->year;

        return $month * 100 + $day > $today->month * 100 + $today->day ? $thisYear - 1 : $thisYear;
    }

    /** This year, unless that date has passed, then next year. */
    private static function comingYear(int $month, int $day): int
    {
        $today = self::today();

        return $month * 100 + $day < $today->month * 100 + $today->day ? $today->year + 1 : $today->year;
    }

    private static function date(int $year, int $month, int $day): ?CarbonImmutable
    {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day, 0, 0, 0, self::timezone());
    }

    private static function label(CarbonImmutable $from, CarbonImmutable $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('F j, Y');
        }

        if ($from->year !== $to->year) {
            return $from->format('F j, Y').' to '.$to->format('F j, Y');
        }

        if ($from->month === $to->month) {
            return $from->format('F j').' to '.$to->format('j, Y');
        }

        return $from->format('F j').' to '.$to->format('F j, Y');
    }
}
