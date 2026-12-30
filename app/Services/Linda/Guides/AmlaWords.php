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
        'amlcs?\d*|a m l c(?: s)?' => 'amlc',
        'amlas?\d*|a m l a(?: s)?|amls?\d*|a m l(?: s)?' => 'amla',
        'ctrs?\d*|c t r(?: s)?' => 'ctr',
        // "from Mabini Str": a street, never when a word that can come before a report stands there.
        '((?<!report |reports )(?:from|in|at|along|near|sa)(?: (?!(?:'.self::NO_STREET.') )\pL+){1,2}) str(?=$| (?:this|last|today|yesterday|ngayong?|karong?|branch))' => '$1 street',
        'strs?\d*|s t r(?: s)?' => 'str',
        's[uo]sp(?:[ei][cks]|et)\pL*|kahina ?hinala\pL*|(?:ma)?kaduda ?duda\pL*|kadudahan\pL*|(?:ma)?katahap\pL*|(?:pinag)?hihinala\pL*|hinala\pL*' => 'SUSPICIOUS',
        'trans(?:action|aks(?:iy|y|i)on)(?:s|g)?' => 'transaction',
        '(?:covered|sakop|saklaw|nasasakop|sinasaklaw)(?: na| nga| ng)?(?: cash)? transaction|transaction (?:na|nga) (?:covered|sakop|saklaw)(?! ng| sa| by)|(?<=makes )(?:a |the )?transaction covered' => 'COVERED',
        'SUSPICIOUS(?: na| nga)? (?:transaction|activity|activities)' => 'SUSPICIOUS',
        'COVERED reports?(?: ctr)?' => 'ctr',
        'SUSPICIOUS reports?(?: str)?' => 'str',
        'tip(?:ped|ping)? ?offs?' => 'tipping',
        'deadlines?|time limits?' => 'deadline',
        'how (?:long|soon|many (?:working |calendar )?days)|(?:until |by )?when|(?:hanggang )?kailan|kanus a|gaano katagal|ilang (?:araw|days)|pila ka (?:adlaw|days)|unsa ka dugay' => 'when',
    ];

    private const NO_STREET = 'an?|the|any|our|my|last|latest|this|that|which|what|each|every|new|open|pending|filed|covered|SUSPICIOUS|suspicious'
        .'|in|on|of|for|to|with|and|or|has|have|had|needs?|got|is|was|may|naay|ang|ng|mga|isang?|usa|ka|among|atong|iyang|aming|ating|kanyang|kay|kang|ni|si';

    /** Any one of these is about AMLA by itself. */
    private const SPEAKS = [
        'amla|amlc|gotracs|goaml|ofacs?|ctr|str|COVERED|SUSPICIOUS|tipping|tip(?:ped|ping)?(?: \pL+){1,3} off|red flag(?:s|ged)?',
        'covered (?:persons?|institutions?|reports?)|unlawful activit(?:y|ies)|transaction monitoring|due diligence|cdd',
        '(?:covered|sakop|saklaw|nasasakop|sinasaklaw) (?:ba|bang|bay)(?: ang| ng| ning| kining| itong| yung| iyong)?(?: mga)? transaction(?! (?:ng|sa) (?:insurance|seguro))',
        '(?:is|are|was|were) (?:\pL+ )*transaction(?: \pL+){0,6} covered(?! (?:by|under|ng|sa))',
        // Also names: Edd, Pep and Peps.
        '(?:an|enhanced|conduct|perform|undergo|undergone|requires?|required|ng|og|ang|mag|pag) edd|edd (?:is |was )?(?:required|needed|done|requirements?|process|procedures?|checks?|forms?|measures?)',
        '(?:what is|whats|explain|do|needs?|cdd (?:or|and|o|at|ug)) edd(?=$| for| on)|^edd (?:for|on)',
        'politically exposed|(?:a|any|all|many|no|our|mga|ang) peps?|are peps|lists? (?:of |all )*peps?|(?:what is|whats) peps?$',
        '(?<=\pL )(?<!'.self::BEFORE_A_NAME.')peps?(?=$| (?:ba|or not)(?!\pL))|^pep ba|peps? (?:status|list|checks?|match(?:es)?|members?|borrowers?|customers?|clients?)',
        'launde?r(?:s|ers?|ing|ed)?|terr?or\pL*|proliferation',
        'watch ?list(?:s|ed)?|sanction(?:s|ed)?|freeze orders?|orders register|screening|screened|rescreen\pL*',
        '(?:to|i|we|you|can|please|pls|mag|pag|ma|na|gi) screen (?!shot|capture|'.self::APPLICATIONS.')\pL+',
        'compliance (?:cases?|officers?|alerts?)|(?<!in )cases? (?:against|about|on|for)|kaso (?:ni|laban|batok)|(?:may|naa|naay|meron|bang|bay) kaso',
        'investigated|under (?:\pL+ ){0,2}investigation|investigations? (?:on|of|about|against|into)|\pL*imbestiga\pL*',
        'reported to (?!date)\pL+|(?:na|ni|gi) ?report(?: (?:ba|na|kaha))* (?:si|sina|sa|ngadto)',
        '(?:is|are|was|were|has|have)(?: (?!(?:payments?|loans?|collections?|balances?|income|expenses?|savings) )\pL+){1,6} reported$',
        // A record's reference, its dashes read as "to" (LindaText::clean()).
        '(?:alr|scr|rpt)(?: to| no| number)? ?\d+|case(?: to \d+| ?(?:no |number )?\d{6,})',
    ];

    private const BEFORE_A_NAME = 'of |for |by |from |to |with |under |and |is |find |show |search |open |member |borrower |client |named |si |ni |kay |kang |ng |sa ';

    private const APPLICATIONS = '(?:(?:the|an?|new|loan) )*(?:applications?|loans?$)';

    /** About AMLA unless the question names what else has alerts or flags: credit scoring, or messages sent. */
    private const SPEAKS_ALONE = [
        'alerts? (?:on|about|against)|(?:does|has) .*alerts?',
        'alerts?(?: \pL+){0,4} (?:si|sina|ni|nina|kay|kang|kina)|(?:si|sina|ni|nina|kay|kang|kina) .*alerts?',
        'alerts?(?: \pL+){0,3} (?:for|of|para) (?!(?:'.self::EVERYDAY.')(?!\pL))\pL+',
        '(?<!loans are )(?<!loans were )(?:flagged|(?:na|gi) ?flag)(?!(?: na| nga)? loans?| (?:as )?(?:overdue|past due|late|unpaid))',
    ];

    private const SOMETHING_ELSE = 'credit|scor\pL*|remind\pL*|(?:texts?|emails?) alerts?|alert (?:texts?|emails?)';

    /** Words of an ordinary question about alerts. Any other word of four letters or more may be a name. */
    private const EVERYDAY = 'the|a|my|our|your|all|any|me|us|you|it|what|whats|who|that|this|these|those|there|which|when|where|with|from|have|were|will|does|show|list|view|many|much'
        .'|day|days|week|weeks|month|months|year|today|todays|yesterday|tomorrow|last|next|recent|latest|morning|afternoon|please|hello|linda'
        .'|loans?|payments?|savings|accounts?|collections?|deposits?|overdue|late|past|due|balances?|settings?|page|menu|sent|send|receive|received'
        .'|sa|ngayong?|kahapon|bukas|araw|linggo|buwan|taon|mayroong?|meron|bang|ilang?|lahat|natin|namin|anong|karong?|gahapon|ugma|adlaw|bulana?|semana|tuig|naay|pila|tanan|nato|namo|unsa|unsay';

    /** The question's words, cleaned, with its AMLA words in one spelling; hidden characters and accents don't split or hide one. */
    public static function read(#[\SensitiveParameter] string $question): string
    {
        $text = LindaText::fold(preg_replace(['/\p{Cf}+/u', '/[’‘`ʼʻ′]/u'], ['', "'"], $question) ?? $question);

        // "Ng's alerts" as "alerts of Ng": cleaning would join the s to the name, and hide a short one.
        $text = LindaText::clean(preg_replace("/(\\pL+)'s?\\s+((?:\\pL+\\s+){0,2}alerts?)(?!\\pL)/iu", '$2 of $1', $text) ?? $text);

        foreach (self::READ_AS as $words => $one) {
            $text = preg_replace(self::whole($words), $one, $text) ?? $text;
        }

        return $text;
    }

    /** @param  string  $text  a question as read() gives it */
    public static function speakOfAmla(#[\SensitiveParameter] string $text): bool
    {
        return self::has(implode('|', self::SPEAKS), $text)
            || preg_match('/^screen (?!'.self::APPLICATIONS.')\pL/u', $text) === 1
            || (self::has('confidential|kumpidensyal|secret', $text) && self::has('reports?', $text))
            || (! self::has(self::SOMETHING_ELSE, $text) && (self::has(implode('|', self::SPEAKS_ALONE), $text) || self::namesMoreThanAlerts($text)));
    }

    /** An alert and a word that isn't everyday: "Marisol alerts" names a person, "alerts today" doesn't. */
    private static function namesMoreThanAlerts(#[\SensitiveParameter] string $text): bool
    {
        return self::has('alerts?', $text) && self::has('(?!(?:'.self::EVERYDAY.'|alerts?)(?!\pL))\pL{4,}', $text);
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
