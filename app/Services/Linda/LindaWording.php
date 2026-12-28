<?php

namespace App\Services\Linda;

use App\Services\Accounting\Money;
use App\Services\Linda\Guides\LindaGuides;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolRegistry;
use Carbon\CarbonImmutable;

/**
 * Every sentence Linda writes, in simple English: "Member", never
 * "Borrower"; money as ₱ with two decimals; dates in Manila, read through
 * LindaPeriod's labels. The server writes each answer from these templates,
 * so no figure in an answer is ever the model's.
 */
final class LindaWording
{
    /**
     * The panel's five suggested questions, word for word
     * (lendyph-frontend src/lib/linda.ts LINDA_SUGGESTED_QUESTIONS).
     */
    public const SUGGESTED_QUESTIONS = [
        'How much have we collected this month?',
        'Which members currently have overdue payments?',
        'How many active loans do we have?',
        'How much have we disbursed this month?',
        'Give me a summary of our lending operation this month.',
    ];

    /** The module each suggested question asks about, so a hidden module's are left out. */
    private const SUGGESTED_MODULES = [
        'How much have we collected this month?' => 'payments',
        'Which members currently have overdue payments?' => 'loans',
        'How many active loans do we have?' => 'loans',
        'How much have we disbursed this month?' => 'loans',
        'Give me a summary of our lending operation this month.' => 'loans',
    ];

    /** What else Linda answers, each with its module, in the order she lists them. */
    private const ALSO_ANSWERS = [
        ['payments', 'payments'],
        ['collection efficiency', 'reports'],
        ['members', 'members'],
        ['the portfolio', 'reports'],
        ['income', 'accounting'],
        ['expenses', 'accounting'],
        ['savings', 'savings'],
        ['share capital', 'share_capital'],
        ['credit scoring risk levels', 'credit_scoring'],
        ['payment reminders', 'loans.reminders'],
        ['CDA readiness and deadlines', 'cda'],
        ['branch and officer performance', 'reports'],
    ];

    /** What Linda helps with when she can't answer, each with its module, in the order she lists them. */
    private const HELPS_WITH = [
        ['collections', 'payments'],
        ['payments', 'payments'],
        ['collection efficiency', 'reports'],
        ['disbursements', 'loans'],
        ['loans', 'loans'],
        ['overdue payments', 'loans'],
        ['members', 'members'],
        ['the portfolio', 'reports'],
        ['income', 'accounting'],
        ['expenses', 'accounting'],
        ['savings', 'savings'],
        ['share capital', 'share_capital'],
        ['credit scoring', 'credit_scoring'],
        ['payment reminders', 'loans.reminders'],
        ['CDA', 'cda'],
        ['branch and officer performance', 'reports'],
    ];

    /** What Linda looks up, each with its module and its number. */
    private const LOOKS_UP = [
        ['a member', 'members', 'BRW-…'],
        ['a loan', 'loans', 'LN-…, EXST-…'],
        ['a receipt', 'payments', 'RCP-…'],
    ];

    /** The longest part of a typed branch name repeated back in a reply. */
    private const ECHO_MAX = 60;

    /** ₱ with two decimals, half up to the centavo: 1500 → "₱1,500.00". */
    public static function money(int|float|string $pesos): string
    {
        return Money::format(Money::toCentavos(is_string($pesos) ? $pesos : (float) $pesos) ?? 0);
    }

    /** Whole centavos as ₱ with two decimals: 150000 → "₱1,500.00". */
    public static function centavos(int $centavos): string
    {
        return Money::format($centavos);
    }

    /** A whole percent, two decimals at most, trailing zeros dropped: 87.5 → "87.5%". */
    public static function percent(int|float $percent): string
    {
        return rtrim(rtrim(number_format((float) $percent, 2, '.', ','), '0'), '.').'%';
    }

    /** A rate as the reports show it, one decimal: 54.35 → "54.4%", 0 → "0.0%". */
    public static function rate(int|float $percent): string
    {
        return number_format((float) $percent, 1, '.', ',').'%';
    }

    /** "1 payment", "1,204 payments". */
    public static function count(int $count, string $singular, ?string $plural = null): string
    {
        return number_format($count).' '.($count === 1 ? $singular : ($plural ?? $singular.'s'));
    }

    /** "from November 1 to 16, 2026", or "on November 16, 2026" for one day. */
    public static function during(LindaPeriod $period): string
    {
        return ($period->from->isSameDay($period->to) ? 'on ' : 'from ').$period->label;
    }

    /** Today's Manila date: "November 16, 2026". */
    public static function today(): string
    {
        return LindaPeriod::today()->format('F j, Y');
    }

    /** "As of today, November 16, 2026" */
    public static function asOfToday(): string
    {
        return 'As of today, '.self::today();
    }

    /**
     * The earliest unpaid instalment, in words. A date before today (Manila)
     * reads as still unpaid: "₱250.00 was due on October 16, 2026 and is
     * still unpaid.", adding "(still within its grace period)" when nothing
     * is past due yet. Today or later reads as the next payment.
     */
    public static function nextDue(int|float|string $amount, string $date, bool $withinGrace = false): string
    {
        $today = LindaPeriod::today()->toDateString();

        if ($date < $today) {
            return self::money($amount).' was due on '.self::date($date).' and is still unpaid'
                .($withinGrace ? ' (still within its grace period).' : '.');
        }

        return 'The next payment, '.self::money($amount).', is due '.($date === $today ? 'today, ' : 'on ').self::date($date).'.';
    }

    /**
     * The note added when a question about figures that are only kept as of
     * today named a period.
     */
    public static function todayOnly(): string
    {
        return 'These figures are as of today; I can\'t show them for an earlier date yet.';
    }

    /**
     * The five questions, one per line, less those about a module hidden in
     * Menu Visibility.
     *
     * @param  list<string>  $hidden
     */
    public static function suggestions(array $hidden = []): string
    {
        $shown = array_filter(self::SUGGESTED_QUESTIONS, fn (string $question): bool => ! in_array(self::SUGGESTED_MODULES[$question] ?? null, $hidden, true));

        return implode("\n", array_map(fn (string $question): string => '- '.$question, $shown));
    }

    /** @return list<array{string, string}> the help words of each tool of a pack that is on, with its module */
    private static function packHelp(): array
    {
        return array_values(array_map(
            fn (LindaTool $tool): array => [(string) $tool->help, $tool->module],
            array_filter(LindaToolRegistry::packTools(), fn (LindaTool $tool): bool => $tool->help !== null),
        ));
    }

    /**
     * What Linda can answer, never naming a module hidden in Menu Visibility.
     *
     * @param  list<string>  $hidden
     */
    public static function unmatched(array $hidden = []): string
    {
        $suggested = self::suggestions($hidden);
        $topics = array_column(array_filter([...self::ALSO_ANSWERS, ...self::packHelp()], fn (array $topic): bool => ! in_array($topic[1], $hidden, true)), 0);
        $lookups = array_values(array_filter(self::LOOKS_UP, fn (array $lookup): bool => ! in_array($lookup[1], $hidden, true)));

        $also = [
            ...($topics === [] ? [] : ['answer about '.self::listed($topics, ', and ')]),
            ...($lookups === [] ? [] : ['look up '.self::listed(array_column($lookups, 0), ' or ').' by name or number ('.implode(', ', array_column($lookups, 2)).')']),
            'tell you where a page is in the menu',
        ];

        return "I can't answer that question yet. "
            .($suggested === '' ? '' : "Here's what I can answer for now:\n\n".$suggested."\n\n")
            .'I can also '.self::listed($also, ', and ').'. '
            .'You can also name a period ("last month") or one of your branches.';
    }

    /** @param  list<string>  $hidden */
    public static function aiOffForNow(array $hidden = []): string
    {
        $suggested = self::suggestions($hidden);

        return "I can't read that question right now.".($suggested === '' ? '' : " These questions still work:\n\n".$suggested);
    }

    /** The local answer to a question about a module hidden in Menu Visibility. */
    public static function turnedOff(): string
    {
        return 'That part of the app is turned off here.';
    }

    /**
     * Items in a sentence: "a", "a and b" ("a or b"), "a, b, and c" ("a, b or c").
     *
     * @param  list<string>  $items
     */
    private static function listed(array $items, string $lastJoin): string
    {
        $items = array_values($items);
        $last = array_pop($items);

        return match (count($items)) {
            0 => (string) $last,
            1 => $items[0].' '.trim(ltrim($lastJoin, ',')).' '.$last,
            default => implode(', ', $items).$lastJoin.$last,
        };
    }

    public static function unclearPeriod(): string
    {
        return 'I couldn\'t tell which dates you mean. Please name a period, like "this month", "last week" or "November 1 to 15, 2026".';
    }

    /** @param  string  $reason  "future", or "over_10_years" */
    /** @param  string  $reason  one of LindaPeriod::REFUSED_* */
    public static function periodRefused(string $reason, bool $future = false): string
    {
        // On a topic that takes the future, dates fail in more ways than a reversed range.
        if ($future && $reason === LindaPeriod::REFUSED_INVALID) {
            return 'I couldn\'t work out those dates. Please give the start and end dates.';
        }

        return match ($reason) {
            LindaPeriod::REFUSED_FUTURE => 'That period is in the future, so there are no figures for it yet. Please ask about today or an earlier date.',
            LindaPeriod::REFUSED_INVALID => 'That period doesn\'t work: its start comes after its end. Try something like "October 1 to 15".',
            LindaPeriod::REFUSED_TOO_FAR => 'I can only look up to one year ahead. Please ask about a nearer period.',
            default => 'That period is longer than 10 years. Please ask about a shorter period.',
        };
    }

    /**
     * The refusal for a question outside the cooperative's figures, followed
     * by what Linda can do (self::helpsWith()), so a refusal always says it.
     *
     * @param  list<string>  $hidden
     */
    public static function unsupported(array $hidden = []): string
    {
        return 'Sorry, I can only answer questions about your cooperative\'s own figures and pages. '.self::helpsWith($hidden);
    }

    /**
     * The help list: every topic Linda answers, her lookups and finding a
     * page, never naming a module hidden in Menu Visibility. "I can help with
     * collections, …, a member, a loan or a receipt, and finding a page." While
     * the `guides` pack is on, it ends with the step-by-step guides.
     *
     * @param  list<string>  $hidden
     */
    public static function helpsWith(array $hidden = []): string
    {
        $topics = array_column(array_filter([...self::HELPS_WITH, ...self::packHelp()], fn (array $topic): bool => ! in_array($topic[1], $hidden, true)), 0);
        $lookups = array_column(array_filter(self::LOOKS_UP, fn (array $lookup): bool => ! in_array($lookup[1], $hidden, true)), 0);

        return 'I can help with '
            .self::listed([
                ...$topics,
                ...($lookups === [] ? [] : [self::listed($lookups, ' or ')]),
                'finding a page',
                ...(LindaGuides::areOn() ? ['step-by-step guides'] : []),
            ], ', and ').'.';
    }

    /**
     * The answer to "What can you do?": the help list, and how to narrow a
     * question.
     *
     * @param  list<string>  $hidden
     */
    public static function capabilities(array $hidden = []): string
    {
        return self::helpsWith($hidden).' You can also name a period ("last month", "Q3") or one of your branches.';
    }

    /**
     * A follow-up that changes only the period or the branch of an open
     * question: Linda keeps no earlier question's text and never sends it to
     * the model, so she asks for the whole question again. Its example names
     * collections and releases, so it is left out while either is hidden.
     *
     * @param  list<string>  $hidden
     */
    public static function askOpenQuestionAgain(array $hidden = []): string
    {
        $example = in_array('payments', $hidden, true) || in_array('loans', $hidden, true)
            ? '.'
            : ', like "Why are our collections lower than our releases last month?"';

        return 'I don\'t keep the words of your earlier question, so I can\'t change its period or branch. '
            .'Please ask the whole question again with the new period or branch'.$example;
    }

    /**
     * What Linda helps with instead, never naming a module hidden in Menu
     * Visibility; word for word as before when nothing is hidden.
     *
     * @param  list<string>  $hidden
     */
    public static function notYet(array $hidden = []): string
    {
        return 'I can\'t answer that yet. '.self::helpsWith($hidden);
    }

    /** @param  list<string>  $hidden */
    public static function notYetWithReport(array $hidden = []): string
    {
        return self::notYet($hidden).' The report linked below may help.';
    }

    public static function savingsNotSetUp(): string
    {
        return 'Savings isn\'t set up in this deployment yet, so there are no savings figures to show.';
    }

    /**
     * Where pages are in the side menu: "Go to Members → New Member in the
     * side menu.", or every place when there are several.
     *
     * @param  list<string>  $paths
     */
    public static function menuPlaces(array $paths): string
    {
        if (count($paths) === 1) {
            return 'Go to '.$paths[0].' in the side menu.';
        }

        $count = [2 => 'two', 3 => 'three', 4 => 'four'][count($paths)] ?? (string) count($paths);

        return 'You\'ll find that in '.$count.' places in the side menu: '.self::listOf($paths).'.';
    }

    public static function menuDenied(): string
    {
        return 'Your role doesn\'t have access to that page. Please ask your administrator if you need it.';
    }

    /** The line that ends an open answer, which the model wrote from the reports' figures. */
    public static function writtenFromFigures(): string
    {
        return 'I wrote this from your reports\' figures; the links below open them.';
    }

    public static function cdaNotSetUp(): string
    {
        return 'No CDA reporting year has been opened yet, so there is no deadline or readiness to show.';
    }

    public static function branchNotFound(string $name): string
    {
        return '"'.self::echoed($name).'" is not among your branches. Please check the branch name and ask again.';
    }

    /** @param  list<string>  $names */
    public static function branchAmbiguous(array $names): string
    {
        return 'More than one of your branches fits that name: '.self::listOf($names).'. Which one do you mean?';
    }

    public static function noBranchAssigned(): string
    {
        return 'No branch is assigned to your account, so there are no figures for you to see. Please ask your administrator to assign one.';
    }

    /** @param  string  $what  what the answer shows, e.g. "collection figures" */
    public static function denied(string $what): string
    {
        return "Your role doesn't have access to the {$what}. Please ask your administrator if you need them.";
    }

    /**
     * The question a lookup asks when it names no member, loan or receipt.
     *
     * @param  'member'|'loan'|'receipt'  $kind
     */
    public static function whichRecord(string $kind): string
    {
        return match ($kind) {
            LindaLookupRequest::LOAN => 'Which loan? Type its loan number (LN-… or EXST-…) or application number (LA-…).',
            LindaLookupRequest::RECEIPT => 'Which receipt? Type its receipt number (RCP-…).',
            default => 'Which member? Type their name or member code (BRW-…).',
        };
    }

    public static function noMemberNamed(string $name): string
    {
        return 'No member named "'.self::echoed($name).'" in your branches.';
    }

    public static function noMemberWithCode(string $code): string
    {
        return 'No member with code '.self::echoed($code).' in your branches.';
    }

    public static function noLoanNumbered(string $number): string
    {
        return 'No loan numbered '.self::echoed($number).' in your branches.';
    }

    public static function noReceiptNumbered(string $number): string
    {
        return 'No receipt numbered '.self::echoed($number).' in your branches.';
    }

    /** For a record number Linda can't look up, by its first part ("JE"). */
    public static function cantLookUpNumber(string $prefix): string
    {
        return 'I can look up members (BRW-…), loans (LN-…, EXST-… or LA-…) and receipts (RCP-…) by their number, but not '
            .self::echoed($prefix).'- numbers yet.';
    }

    /**
     * A loan's status as the loan pages word it (LOAN_STATUS_LABELS in the
     * frontend), from Loan::displayStatus(): released and ongoing read
     * "Current", one past grace "Past Due".
     */
    public static function loanStatus(?string $status): string
    {
        return match ($status) {
            'draft' => 'Draft',
            'for_review' => 'For Approval',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
            'released', 'ongoing' => 'Current',
            'past_due' => 'Past Due',
            'completed' => 'Completed',
            'defaulted' => 'Defaulted',
            'restructured' => 'Restructured',
            'void' => 'Voided',
            default => ucwords(str_replace('_', ' ', (string) $status)),
        };
    }

    /** A payment method in words, as the reports word it. */
    public static function paymentMethod(?string $method): string
    {
        return match ($method) {
            'cash' => 'Cash',
            'gcash' => 'GCash',
            'maya' => 'Maya',
            'bank_transfer' => 'Bank Transfer',
            'online' => 'Online',
            'auto_pay' => 'Auto-pay',
            null, '' => 'Not recorded',
            default => ucwords(str_replace('_', ' ', $method)),
        };
    }

    /** A `YYYY-MM-DD` date in words: "December 1, 2026". */
    public static function date(string $date): string
    {
        return CarbonImmutable::parse($date, LindaPeriod::timezone())->format('F j, Y');
    }

    /** "A, B and C" */
    public static function listOf(array $items): string
    {
        $items = array_values($items);

        if (count($items) <= 1) {
            return implode('', $items);
        }

        return implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1];
    }

    /** "for Main Branch", "across all your branches", "across all branches" */
    public static function forScope(LindaScope $scope): string
    {
        return (str_starts_with($scope->label, 'all ') ? 'across ' : 'for ').$scope->label;
    }

    /**
     * A typed name as repeated back: spaces squeezed, control characters
     * dropped, cut to a sensible length.
     */
    public static function echoed(string $name): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}]/u', '', $name)));

        return mb_strlen($clean) > self::ECHO_MAX ? rtrim(mb_substr($clean, 0, self::ECHO_MAX)).'…' : $clean;
    }

    /**
     * For a question that names a staff member without asking how they
     * perform: answered locally, never by the model (D2).
     */
    public static function staffNotYet(): string
    {
        return 'I can\'t answer questions about one staff member yet. I can rank account officers and collectors: ask "Who are the top account officers this month?"';
    }

    /**
     * For a question that names a co-maker, a GCash walk-in or a CDA officer
     * who isn't a linked member: answered locally, never by the model (D2).
     */
    public static function otherPersonNotYet(): string
    {
        return 'I can\'t look up co-makers, walk-ins or CDA officers yet. Open the loan, the GCash page or Officers & Trainings to see them.';
    }
}
