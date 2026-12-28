<?php

namespace Tests\Unit\Linda\Packs;

use App\Services\Linda\Tools\Packs\LindaPacks;

/** Puts the sample pack in place of the real ones, for one test. */
trait WithSamplePack
{
    protected function samplePack(bool $on = true): void
    {
        $this->app->instance(LindaPacks::class, new class extends LindaPacks
        {
            public function all(): array
            {
                return ['sample' => SamplePack::class];
            }
        });
        config()->set('linda.packs', $on ? ['sample'] : []);
    }
}
