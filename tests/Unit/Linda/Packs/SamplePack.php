<?php

namespace Tests\Unit\Linda\Packs;

use App\Services\Linda\Tools\Packs\LindaPack;

/** The sample pack: one tool. */
final class SamplePack extends LindaPack
{
    public static function tools(): array
    {
        return [SampleAnswer::class];
    }
}
