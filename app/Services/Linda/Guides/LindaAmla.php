<?php

namespace App\Services\Linda\Guides;

use App\Models\User;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaText;
use App\Services\Linda\LindaVisibility;
use App\Services\Linda\Tools\Packs\LindaPacks;

/**
 * Every question that speaks of AMLA, while the `amla` pack is on. The law
 * forbids telling anyone about a covered or suspicious transaction report, so
 * Linda has only fixed texts here: the general rules, the steps of four
 * screens, and one answer for everything else, the same whether or not the
 * person or record asked about exists. No AMLA record is ever read.
 */
final class LindaAmla
{
    public const DENIED = 'Your role doesn\'t have access to that part of the app. Please ask your administrator if you need it.';

    public const NO_RECORDS = "I can't talk about members, transactions, alerts, cases or reports when it comes to AMLA. The AMLA screens show what your role may see.\n\n"
        .'I can explain what a covered transaction is, what makes a transaction suspicious, the time limits for reporting and why reports are confidential. '
        .'I can also show you how to review an alert, prepare a covered or suspicious transaction report, and screen a member.';

    /** The page every AMLA permission starts from, also this answer's link. */
    private const DASHBOARD = '/amla';

    /** @var list<class-string<LindaGuide>> */
    private const GUIDES = [ReviewAlertGuide::class, PrepareCtrGuide::class, PrepareStrGuide::class, ScreenMemberGuide::class];

    public function __construct(private readonly LindaVisibility $visibility) {}

    /** The answer to a question that speaks of AMLA; null for any other, and while the pack is off. */
    public function answer(User $user, #[\SensitiveParameter] string $question): ?LindaReply
    {
        if (! isset(app(LindaPacks::class)->active()['amla']) || ! AmlaWords::speakOfAmla(AmlaWords::read($question))) {
            return null;
        }

        if ($this->visibility->hidesPage(self::DASHBOARD)) {
            return $this->visibility->turnedOff(LindaIntent::HowTo);
        }

        if (! $user->can('amla:view')) {
            return self::reply(self::DENIED, 'denied');
        }

        $rule = AmlaRules::asked(self::words($question));

        if ($rule !== null) {
            return self::reply(AmlaRules::text($rule));
        }

        $guide = self::guide($question);

        if ($guide === null) {
            return self::reply(self::NO_RECORDS, links: [['label' => 'Open AMLA Dashboard', 'url' => self::DASHBOARD]]);
        }

        return $guide->canOpen($user)
            ? self::reply($guide->text(), links: [['label' => 'Open '.$guide::PAGE['title'], 'url' => $guide::PAGE['route']]])
            : self::reply(self::DENIED, 'denied');
    }

    /** The guide a "how" question asks for, found only when every word is understood. */
    public static function guide(#[\SensitiveParameter] string $question): ?LindaGuide
    {
        $words = self::words($question);

        if (! in_array(array_shift($words), ['how', 'paano', 'pano', 'papaano', 'unsaon'], true)) {
            return null;
        }

        $words = array_values(array_diff($words, AmlaRules::FILLERS));

        foreach (self::GUIDES as $class) {
            $guide = new $class;

            if ($guide->answers($words)) {
                return $guide;
            }
        }

        return null;
    }

    /** @return list<string> the question's words after its greeting */
    private static function words(#[\SensitiveParameter] string $question): array
    {
        return LindaText::words(preg_replace('/^(?:(?:hi|hello|hey|please|pls|linda) )+/', '', AmlaWords::read($question)) ?? '');
    }

    /**
     * Named in the question log as any how-to answer is, so the log doesn't
     * tell who asked about AMLA.
     *
     * @param  list<array{label: string, url: string}>  $links
     */
    private static function reply(string $answer, string $outcome = 'answered', array $links = []): LindaReply
    {
        return new LindaReply(LindaIntent::HowTo->value, $answer, $outcome, links: $links, answerFunction: 'HowToAnswer');
    }
}
