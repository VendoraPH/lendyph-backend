<?php

namespace App\Services\Linda\Guides;

use App\Services\Linda\LindaText;
use App\Services\Linda\Tools\Packs\LindaPacks;

/**
 * Finds the guide a question asks for. As in LindaMenu, every word must be
 * understood, so a question with a name, a record number or another action in
 * it finds none. Only "how" questions do: "where" asks for the page alone.
 */
final class LindaGuides
{
    /** @var list<class-string<LindaGuide>> */
    private const ALL = [
        ShareCapitalLedgerGuide::class,
        NewMemberGuide::class,
        LoanApplicationGuide::class,
        RecordPaymentGuide::class,
        ApproveLoanGuide::class,
        TimeDepositGuide::class,
        RecordExpenseGuide::class,
        ExportReportGuide::class,
    ];

    private const GREETINGS = ['hi', 'hello', 'please', 'pls', 'kindly', 'po'];

    private const ASKING = ['how', 'paano', 'pano', 'papaano', 'unsaon'];

    /** Words that change nothing about which guide is asked for. */
    private const FILLERS = [
        'a', 'an', 'the', 'i', 'we', 'you', 'do', 'can', 'could', 'should', 'to', 'my', 'our', 'for', 'of', 'in', 'on', 'from', 'and',
        'please', 'pls', 'new', 'page', 'app', 'system', 'lendy',
        'po', 'ba', 'ang', 'ng', 'mga', 'sa', 'ko', 'ako', 'natin', 'namin', 'tayo', 'kami', 'yung', 'na', 'at', 'mag', 'pag', 'para', 'nang',
        'isang', 'bago', 'bagong',
        'og', 'ug', 'nga', 'nako', 'nato', 'namo', 'ta', 'usa', 'ka', 'bag', 'ong',
    ];

    /** Whether the `guides` pack is on (LINDA_PACKS). */
    public static function areOn(): bool
    {
        return isset(app(LindaPacks::class)->active()['guides']);
    }

    /** The guide a question asks for, or null when none does or the pack is off. */
    public static function find(#[\SensitiveParameter] string $question): ?LindaGuide
    {
        if (! self::areOn()) {
            return null;
        }

        $words = LindaText::words(LindaText::clean($question));

        while ($words !== [] && in_array($words[0], self::GREETINGS, true)) {
            array_shift($words);
        }

        if (! in_array(array_shift($words), self::ASKING, true)) {
            return null;
        }

        $words = array_values(array_diff($words, self::FILLERS));

        foreach (self::ALL as $class) {
            $guide = new $class;

            if ($guide->answers($words)) {
                return $guide;
            }
        }

        return null;
    }
}
