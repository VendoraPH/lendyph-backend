<?php

namespace App\Http\Requests\Branding;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → Branding's identity fields (PUT /api/settings/branding), and the
 * same rules for a change Vendora CRM sends (Vendora Settings Link). Only the
 * fields sent are validated and written.
 */
class UpdateBrandingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('settings:update') === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'organization_name' => ['nullable', 'string', 'max:255'],
            'organization_address' => ['nullable', 'string', 'max:500'],
            'organization_contact' => ['nullable', 'string', 'max:255'],
        ];
    }
}
