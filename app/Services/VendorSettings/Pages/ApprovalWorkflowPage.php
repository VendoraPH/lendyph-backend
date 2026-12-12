<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\ApprovalWorkflowSetting;

/** Settings → Approval Workflow: each chain as a count of its steps, locked (who approves). */
final class ApprovalWorkflowPage extends SettingsPage
{
    private const CHAINS = [
        ApprovalWorkflowSetting::TYPE_NORMAL => 'Loan approval chain',
        ApprovalWorkflowSetting::TYPE_POLICY_EXCEPTION => 'Policy exception chain',
        ApprovalWorkflowSetting::TYPE_CDA => 'CDA reports review',
    ];

    public function key(): string
    {
        return 'approval_workflow';
    }

    public function label(): string
    {
        return 'Approval Workflow';
    }

    public function fields(): array
    {
        $stored = ApprovalWorkflowSetting::query()->pluck('steps', 'type');
        $fields = [];

        foreach (self::CHAINS as $type => $label) {
            $steps = $stored->get($type);
            $steps = is_array($steps) && $steps !== [] ? $steps : ApprovalWorkflowSetting::defaultStepsFor($type);
            $text = $type === ApprovalWorkflowSetting::TYPE_CDA && $steps === [] ? 'A single review' : self::countOf(count($steps), 'step');
            $fields[] = self::summary($type, $label, $text, self::APPROVALS);
        }

        return $fields;
    }
}
