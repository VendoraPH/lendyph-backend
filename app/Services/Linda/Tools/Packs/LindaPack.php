<?php

namespace App\Services\Linda\Tools\Packs;

use App\Services\Linda\Answers\Answer;

/**
 * A group of tools one switch turns on (LINDA_PACKS), with the pages they
 * link. Static and the same on every call, like a tool's own description.
 */
abstract class LindaPack
{
    /** @return list<class-string<Answer>> its tools, in the order open questions read them */
    public static function tools(): array
    {
        return [];
    }

    /**
     * Pages its answers link by key, beside LindaLinks' own (which a pack never
     * replaces). `needs` is every permission the page itself needs; `dated` and
     * `by_branch` say its page reads `?from=&to=` and `?branch=`.
     *
     * @return array<string, array{label: string, url: string, needs: list<string>, dated?: bool, by_branch?: bool}>
     */
    public static function pages(): array
    {
        return [];
    }
}
