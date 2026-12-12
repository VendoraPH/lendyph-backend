<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\Linda\UpdateLindaSettingsRequest;
use App\Models\User;
use App\Services\Linda\LindaSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → Linda: the model. Her key, monthly cap and switch stay on the
 * server and aren't listed.
 */
final class LindaPage extends SettingsPage
{
    public function __construct(private readonly LindaSettings $settings) {}

    public function key(): string
    {
        return 'linda';
    }

    public function label(): string
    {
        return 'Linda';
    }

    public function fields(): array
    {
        $options = array_map(fn (array $model): array => ['value' => $model['id'], 'label' => $model['label']], $this->settings->models());

        return [
            self::editable('model', 'Model', 'choice', $this->settings->model(), options: $options),
        ];
    }

    protected function form(): string
    {
        return UpdateLindaSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        $this->settings->update((string) $form->validated('model'), $by);
    }
}
