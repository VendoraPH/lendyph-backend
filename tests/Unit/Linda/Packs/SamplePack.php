<?php

namespace Tests\Unit\Linda\Packs;

use App\Services\Linda\Tools\Packs\LindaPack;

/** The sample pack: one tool, and pages of its own (one needs a permission the tool doesn't). */
final class SamplePack extends LindaPack
{
    public static function tools(): array
    {
        return [SampleAnswer::class];
    }

    public static function pages(): array
    {
        return [
            'field_visits' => ['label' => 'Open Field Visits', 'url' => '/savings/field-visits', 'needs' => ['savings:view'], 'dated' => true, 'by_branch' => true],
            'field_visit_rules' => ['label' => 'Open Field Visit Rules', 'url' => '/settings/loans', 'needs' => ['settings:update']],
            // A pack never replaces one of Linda's own pages.
            'daily_collection' => ['label' => 'Open Something Else', 'url' => '/elsewhere', 'needs' => ['savings:view']],
        ];
    }
}
