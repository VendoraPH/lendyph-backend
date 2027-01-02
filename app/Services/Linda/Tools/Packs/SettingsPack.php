<?php

namespace App\Services\Linda\Tools\Packs;

use App\Services\BranchAccess;
use App\Services\Linda\Answers\LoanSettingChangesAnswer;

/** Settings: recent changes to loan products, fees and penalties. */
final class SettingsPack extends LindaPack
{
    public static function tools(): array
    {
        return [LoanSettingChangesAnswer::class];
    }

    /** The Audit Trail reads no filter from its address, so its link carries none. */
    public static function pages(): array
    {
        return [
            'audit_trail' => ['label' => 'Open Audit Trail', 'url' => '/audit-trail', 'needs' => ['audit_logs:view', BranchAccess::VIEW_ALL]],
        ];
    }
}
