<?php

namespace App\Services\Linda\Tools\Packs;

use App\Services\Linda\Answers\Answer;

/**
 * A group of tools one switch turns on (LINDA_PACKS). Static and the same on
 * every call, like a tool's own description.
 */
abstract class LindaPack
{
    /** @return list<class-string<Answer>> its tools, in the order open questions read them */
    public static function tools(): array
    {
        return [];
    }
}
