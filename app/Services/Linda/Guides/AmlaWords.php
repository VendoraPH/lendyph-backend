<?php

namespace App\Services\Linda\Guides;

use App\Services\Linda\LindaText;

/**
 * Whether a question speaks of AMLA, in English, Tagalog or Bisaya. Read on
 * the question's words alone: no name is looked up, so nothing tells whether
 * one exists.
 */
final class AmlaWords
{
    /**
     * Spellings read as one word, in this order. An upper-case word can't come
     * from a question, which is lower case by then.
     */
    private const READ_AS = [
        'amlc|a m l c' => 'amlc',
        'amla|a m l a|aml|a m l' => 'amla',
        'ctrs?|c t r(?: s)?' => 'ctr',
        'strs?|s t r(?: s)?' => 'str',
        'susp(?:[ei][ck]|et)\pL*|kahina ?hinala\pL*|(?:ma)?kaduda ?duda\pL*|kadudahan\pL*|(?:ma)?katahap\pL*|(?:pinag)?hihinala\pL*|hinala\pL*' => 'SUSPICIOUS',
        'trans(?:action|aks(?:iy|y|i)on)(?:s|g)?' => 'transaction',
        '(?:covered|sakop|saklaw|nasasakop|sinasaklaw)(?: na| nga| ng)?(?: cash)? transaction|transaction (?:na|nga) (?:covered|sakop|saklaw)(?! ng| sa| by)|(?<=makes )(?:a |the )?transaction covered' => 'COVERED',
        'SUSPICIOUS(?: na| nga)? (?:transaction|activity|activities)' => 'SUSPICIOUS',
        'COVERED reports?(?: ctr)?' => 'ctr',
        'SUSPICIOUS reports?(?: str)?' => 'str',
        'tip(?:ping)? off' => 'tipping',
        'deadlines?|time limits?' => 'deadline',
        'how (?:long|soon|many (?:working |calendar )?days)|(?:until |by )?when|(?:hanggang )?kailan|kanus a|gaano katagal|ilang (?:araw|days)|pila ka (?:adlaw|days)|unsa ka dugay' => 'when',
    ];

    /** Any one of these is about AMLA by itself. */
    private const SPEAKS = [
        'amla|amlc|gotracs|goaml|ctr|str|COVERED|SUSPICIOUS|tipping',
        'covered (?:persons?|institutions?|reports?)|unlawful activit(?:y|ies)|transaction monitoring|due diligence|cdd|edd',
        'launde?r(?:ing|ed)?|terror\pL*|proliferation|politically exposed|a pep|peps',
        'watch ?list(?:s|ed)?|sanction(?:s|ed)?|freeze orders?|orders register|screening|screened|rescreen\pL*',
        '(?:to|i|we|you|can|please|pls|mag|pag|ma|na|gi) screen (?!shot|capture)\pL+',
        'compliance (?:cases?|officers?|alerts?)|(?<!in )cases? (?:against|about|on)',
        // A record's reference, its dashes read as "to" (LindaText::clean()).
        '(?:alr|scr|rpt|case)(?: to| no| number)? \d+',
    ];

    /** About AMLA unless the question names what else has alerts or flags: credit scoring, or messages sent. */
    private const SPEAKS_ALONE = [
        '(?:review|reviewhin|handle|close|assign|escalate|investigate|resolve|suriin|susihon|susiha)(?: \pL+){0,3} alerts?',
        'alerts? (?:on|about|against|kay|kang|ni)|(?:does|has) .*alerts?|flagged|(?:na|gi) ?flag',
    ];

    private const SOMETHING_ELSE = 'credit|risk|scor\pL*|sms|texts?|emails?|remind\pL*';

    /** The question's words, cleaned, with its AMLA words in one spelling; hidden characters and accents don't split or hide one. */
    public static function read(#[\SensitiveParameter] string $question): string
    {
        $text = LindaText::clean(LindaText::fold(preg_replace('/\p{Cf}+/u', '', $question) ?? $question));

        foreach (self::READ_AS as $words => $one) {
            $text = preg_replace(self::whole($words), $one, $text) ?? $text;
        }

        return $text;
    }

    /** @param  string  $text  a question as read() gives it */
    public static function speakOfAmla(#[\SensitiveParameter] string $text): bool
    {
        return self::has(implode('|', self::SPEAKS), $text)
            || preg_match('/^screen \pL/u', $text) === 1
            || (self::has('confidential|kumpidensyal|secret', $text) && self::has('reports?', $text))
            || (self::has(implode('|', self::SPEAKS_ALONE), $text) && ! self::has(self::SOMETHING_ELSE, $text));
    }

    private static function has(string $words, #[\SensitiveParameter] string $text): bool
    {
        return preg_match(self::whole($words), $text) === 1;
    }

    private static function whole(string $words): string
    {
        return '/(?<![\pL\pN])(?:'.$words.')(?![\pL\pN])/u';
    }
}
