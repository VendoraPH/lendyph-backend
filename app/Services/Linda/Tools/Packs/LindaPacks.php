<?php

namespace App\Services\Linda\Tools\Packs;

/**
 * Every tool pack, and the one place that reads which are on
 * (`linda.packs`, LINDA_PACKS). Read on each call, so a change of the switch
 * is seen at once. Resolved from the container, so a test can put a pack of
 * its own here.
 */
class LindaPacks
{
    /** @return array<string, class-string<LindaPack>> every pack by its name in LINDA_PACKS */
    public function all(): array
    {
        return [
            'loans' => LoansPack::class,
            'savings' => SavingsPack::class,
            'payments' => PaymentsPack::class,
            'settings' => SettingsPack::class,
            'guides' => GuidesPack::class,
            'amla' => AmlaPack::class,
        ];
    }

    /**
     * The packs that are on, by name. In all()'s order whatever the setting's,
     * so the provider is sent the same text; an unknown name turns nothing on.
     *
     * @return array<string, class-string<LindaPack>>
     */
    final public function active(): array
    {
        return array_intersect_key($this->all(), array_flip((array) config('linda.packs', [])));
    }
}
