<?php

namespace App\Services\Linda\Guides;

/**
 * The general AMLA rules Linda explains, in fixed texts. Sources: RA 9160 as
 * amended by RA 10365 and RA 11521, its 2018 Implementing Rules (as amended
 * January 2021) and the AMLC's Guidelines on Transaction Reporting (GoTRACS).
 */
final class AmlaRules
{
    private const GENERAL = 'This is general information. The compliance officer decides.';

    private const WHAT = ['what', 'whats', 'explain', 'define', 'ano', 'anong', 'unsa', 'unsay'];

    private const MEANING = ['does', 'mean', 'means', 'meaning', 'makes', 'counts', 'as', 'considered', 'ibig', 'sabihin', 'kahulugan', 'pasabot', 'isang'];

    /**
     * Each rule: the groups of words that ask for it (one of each must be
     * there), the other words it may hold, and its text.
     *
     * @var array<string, array{asked: list<list<string>>, may_hold: list<string>, text: string}>
     */
    public const TOPICS = [
        'covered' => [
            'asked' => [self::WHAT, ['COVERED', 'ctr']],
            'may_hold' => self::MEANING,
            'text' => 'A covered transaction is one of more than ₱500,000.00 in cash or something equal to cash. '
                .'Casinos, real estate, and dealers in jewelry, precious metals or precious stones have their own amounts. '
                .'A business covered by the Anti-Money Laundering Act (RA 9160) reports it to the Anti-Money Laundering Council (AMLC) in a covered transaction report (CTR).',
        ],
        'suspicious' => [
            'asked' => [[...self::WHAT, 'when'], ['SUSPICIOUS', 'str']],
            'may_hold' => [...self::MEANING, 'transaction'],
            'text' => "A transaction of any amount is suspicious when at least one of these is true:\n"
                ."- There is no clear legal or trade obligation, purpose or economic reason for it.\n"
                ."- The client is not properly identified.\n"
                ."- The amount does not fit the client's business or financial capacity.\n"
                ."- It seems arranged to avoid being reported.\n"
                ."- It does not fit the client's profile or past transactions.\n"
                ."- It is related in any way to an unlawful activity that is about to happen, is happening or has happened.\n"
                ."- It is similar to any of these.\n\n"
                .'An attempt that did not go through can count too. A business covered by the Anti-Money Laundering Act (RA 9160) reports it to the Anti-Money Laundering Council (AMLC) in a suspicious transaction report (STR).',
        ],
        'time limits' => [
            'asked' => [
                ['when', 'deadline'],
                ['deadline', 'due', 'report', 'reports', 'reported', 'reporting', 'ireport', 'file', 'filed', 'filing', 'submit', 'submitted'],
                ['COVERED', 'SUSPICIOUS', 'ctr', 'str', 'amla'],
            ],
            'may_hold' => ['what', 'whats', 'ano', 'unsa', 'have', 'must', 'need', 'be', 'and', 'dapat', 'kailangan'],
            'text' => "The time limits for reporting to the Anti-Money Laundering Council (AMLC) are:\n"
                ."- Covered transaction report (CTR): within 5 working days from the day of the transaction.\n"
                ."- Suspicious transaction report (STR): within the next working day after the suspicion is established or the transaction is found to be suspicious.\n\n"
                .'Weekends, regular holidays and officially declared non-working days are not counted.',
        ],
        'confidential' => [
            'asked' => [
                ['confidential', 'kumpidensyal', 'secret', 'tipping'],
                ['why', 'bakit', 'ngano', 'nganong', 'is', 'are', ...self::WHAT],
            ],
            'may_hold' => ['report', 'reports', 'kept', 'ctr', 'str', 'amla', 'COVERED', 'SUSPICIOUS', 'transaction'],
            'text' => 'Reports are confidential because the law says so. Under Section 9 of the Anti-Money Laundering Act (RA 9160), '
                .'a covered business, its officers and its employees may not tell anyone that a covered or suspicious transaction was reported or is about to be reported, '
                ."what the report says, or anything else about it. This holds for telling it directly or indirectly, in any way. Breaking this rule is a crime.\n\n"
                .'Letting the customer know is called tipping off. It is not allowed at any time while a transaction is being checked and reported.',
        ],
    ];

    /** Words that change nothing about which rule or guide is asked for. */
    private const FILLERS = [
        'a', 'an', 'the', 'is', 'are', 'of', 'for', 'to', 'in', 'on', 'i', 'we', 'you', 'do', 'can', 'should', 'please', 'pls',
        'po', 'ba', 'ang', 'ng', 'mga', 'sa', 'na', 'ay', 'ko', 'natin', 'namin', 'mag', 'pag', 'nga', 'og', 'ug', 'nako', 'nato', 'namo',
    ];

    /**
     * The rule a question asks for, or null when even one of its words isn't
     * understood: that word may be a name.
     *
     * @param  list<string>  $words  as AmlaWords::read() gives them
     */
    public static function asked(#[\SensitiveParameter] array $words): ?string
    {
        foreach (self::TOPICS as $name => $topic) {
            $allAsked = array_all($topic['asked'], fn (array $group): bool => array_intersect($words, $group) !== []);

            if ($allAsked && array_diff(self::withoutFillers($words), $topic['may_hold'], ...$topic['asked']) === []) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The words that matter. Right after "for", "of" or "on" a filler is a
     * surname (Ang, Ng, An, Ko), so it stays; an article there doesn't count.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    public static function withoutFillers(#[\SensitiveParameter] array $words): array
    {
        $kept = [];

        foreach ($words as $at => $word) {
            $afterLead = $at > 0 && in_array($words[$at - 1], ['for', 'of', 'on', 'para', 'kay', 'kang', 'ni', 'si'], true);
            $article = in_array($word, ['a', 'the'], true) || ($word === 'an' && in_array($words[$at + 1] ?? '', ['str', 'amla', 'alert'], true));

            if (($afterLead && ! $article) || ! in_array($word, self::FILLERS, true)) {
                $kept[] = $word;
            }
        }

        return $kept;
    }

    public static function text(string $name): string
    {
        return self::TOPICS[$name]['text']."\n\n".self::GENERAL;
    }
}
