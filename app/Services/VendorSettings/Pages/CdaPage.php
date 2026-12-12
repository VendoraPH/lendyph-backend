<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\Cda\UpdateCdaSettingsRequest;
use App\Models\CdaSetting;
use App\Models\User;
use App\Services\Cda\CdaSettingsWriter;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → CDA: the deadlines are editable; the reminder days and required
 * trainings are lists, shown as summaries; the asset size bounds are peso
 * amounts, shown in words ("₱3,000,000.00") as money summaries.
 */
final class CdaPage extends SettingsPage
{
    private const CLASSES = ['micro' => 'Micro', 'small' => 'Small', 'medium' => 'Medium'];

    public function key(): string
    {
        return 'cda';
    }

    public function label(): string
    {
        return 'CDA Compliance';
    }

    public function fields(): array
    {
        $setting = CdaSetting::query()->orderBy('id')->first();
        $values = $setting?->only(array_keys(CdaSetting::DEFAULTS)) ?? CdaSetting::DEFAULTS;
        $thresholds = (array) ($values['asset_class_thresholds'] ?? []);
        $trainings = array_filter((array) ($values['required_trainings'] ?? []));

        $fields = [
            self::editable('annual_deadline_days', 'Annual reports due (days after Dec 31)', 'integer', (int) $values['annual_deadline_days']),
            self::editable('mediation_deadline_days', 'Mediation reports due (days after each half)', 'integer', (int) $values['mediation_deadline_days']),
            self::summary('reminder_days', 'Remind this many days before', self::listInWords((array) $values['reminder_days'])),
            self::summary('required_trainings', 'Required trainings', $trainings === [] ? 'None' : self::countOf(count($trainings), 'position').' set'),
        ];

        foreach (self::CLASSES as $class => $label) {
            $fields[] = self::summary('asset_class_'.$class, 'Asset size: '.$label.' (up to)', self::pesos($thresholds[$class] ?? null), self::MONEY);
        }

        return $fields;
    }

    protected function form(): string
    {
        return UpdateCdaSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        CdaSettingsWriter::save($form->validated(), $by);
    }
}
