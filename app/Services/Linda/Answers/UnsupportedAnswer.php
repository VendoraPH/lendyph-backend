<?php

namespace App\Services\Linda\Answers;

use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaVisibility;
use App\Services\Linda\LindaWording;

/**
 * A question outside lending figures: the fixed refusal, with no figures
 * and no links, followed by the help list (never naming a module hidden in
 * Menu Visibility).
 */
final class UnsupportedAnswer
{
    public static function reply(): LindaReply
    {
        return new LindaReply(
            LindaIntent::UnsupportedQuestion->value,
            LindaWording::unsupported(app(LindaVisibility::class)->hidden()),
            'unsupported',
            answerFunction: class_basename(self::class),
        );
    }
}
