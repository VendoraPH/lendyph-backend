<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\CreditScoring\UpdateCreditScoringSettingsRequest;
use App\Models\CreditScoringSetting;
use App\Models\User;
use App\Services\CreditScoring\Api\SettingsEditor;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → Credit Scoring: the advisory policy levels, which never change a
 * loan, are editable. The privacy notice is long text with its own version,
 * and the scorecard has its own revisions, so both are summaries.
 */
final class CreditScoringPage extends SettingsPage
{
    private const LABELS = [
        'dsr_manageable_max' => 'Manageable debt service ratio, up to (%)',
        'dsr_caution_max' => 'Caution debt service ratio, up to (%)',
        'capacity_share' => 'Share of income for loan payments (%)',
        'max_active_loans' => 'Active loans allowed',
        'hard_past_due_days' => 'Hard flag after (days past due)',
        'decline_alert_points' => 'Alert on a score drop of (points)',
    ];

    public function __construct(private readonly SettingsEditor $editor) {}

    public function key(): string
    {
        return 'credit_scoring';
    }

    public function label(): string
    {
        return 'Credit Scoring';
    }

    public function fields(): array
    {
        $setting = CreditScoringSetting::query()->orderBy('id')->first();
        $fields = [];

        foreach (self::LABELS as $name => $label) {
            $fields[] = in_array($name, SettingsEditor::RATES, true)
                ? self::editable($name, $label, 'decimal', self::plain($setting?->{$name}))
                : self::editable($name, $label, 'integer', $setting === null ? null : (int) $setting->{$name});
        }

        $fields[] = self::summary('privacy_notice', 'Privacy notice', $setting?->notice_version === null ? 'Not set' : 'Version '.$setting->notice_version);
        $fields[] = self::summary('score_model_version', 'Scorecard', ($version = $setting?->currentRevision()->value('version')) === null ? 'Not set' : 'Version '.$version);

        return $fields;
    }

    protected function form(): string
    {
        return UpdateCreditScoringSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        /** @var UpdateCreditScoringSettingsRequest $form */
        $this->editor->save($by, $form->values());
    }
}
