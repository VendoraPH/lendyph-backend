<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\LoanOrigination\UpdateOriginationSettingsRequest;
use App\Models\Branch;
use App\Models\OriginationRuleRevision;
use App\Models\OriginationSetting;
use App\Models\User;
use App\Services\LoanOrigination\OriginationSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Loans → Loan Origination → Settings. Accepting applications and every
 * applicant message can message people, so they are locked; the affordability
 * thresholds and the approved-member release rule decide who gets a loan, so
 * they are locked as money (the debt-to-income rate and the coverage ratio in
 * words, "40%" and "1.25"); how long drafts and files are kept deletes
 * applicants' records, so it is locked too (contract §9); the lists are
 * summaries. The rest are editable.
 */
final class OriginationPage extends SettingsPage
{
    private const MESSAGES = [
        'application_confirmation' => 'Confirmation',
        'incomplete_reminder' => 'Unfinished application reminder',
        'document_request' => 'Document requests',
        'status_change' => 'Progress updates',
        'decision' => 'Decision',
    ];

    public function __construct(private readonly OriginationSettings $settings) {}

    public function key(): string
    {
        return 'origination';
    }

    public function label(): string
    {
        return 'Loan Origination';
    }

    public function fields(): array
    {
        $setting = OriginationSetting::query()->orderBy('id')->first();
        $rules = OriginationRuleRevision::query()->orderByDesc('version')->first()?->rules ?? [];
        $notifications = (array) ($setting?->notifications ?? []);
        $branches = Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $branchOptions = [['value' => null, 'label' => 'None'], ...$branches->map(fn (Branch $branch): array => ['value' => (int) $branch->id, 'label' => (string) $branch->name])->all()];
        $editable = $setting !== null;

        $field = fn (array $row): array => $editable ? $row : [...$row, 'editable' => false];

        $fields = [
            self::locked('online_applications_enabled', 'Accept online applications', 'boolean', (bool) $setting?->online_applications_enabled, self::MESSAGING),
            self::locked('require_approved_member', 'Release a loan only to an approved member', 'boolean', (bool) $setting?->require_approved_member, self::MONEY),
            $field(self::editable('default_branch_id', 'Default branch', 'choice', $setting?->default_branch_id, path: 'general.default_branch_id', nullable: true, options: $branchOptions)),
            $field(self::editable('reference_format', 'Reference format', 'text', $setting?->referenceFormat(), path: 'general.reference_format')),
            self::locked('draft_expiration_days', 'Delete unsubmitted drafts after (days)', 'integer', $setting?->draft_expiration_days, self::DELETES_RECORDS),
            $field(self::editable('estimated_minutes', 'Time to complete, shown to applicants (minutes)', 'integer', $setting?->estimated_minutes, path: 'general.estimated_minutes', nullable: true)),
            self::summary('max_dti', 'Highest debt-to-income', self::rate($rules['max_dti'] ?? null), self::MONEY),
            self::summary('min_coverage', 'Lowest payment coverage', self::plain($rules['min_coverage'] ?? null) ?? '—', self::MONEY),
            self::summary('min_remaining_income', 'Lowest remaining income', self::pesos($rules['min_remaining_income'] ?? null), self::MONEY),
            self::locked('require_verified_income', 'Require a verified income', 'boolean', (bool) ($rules['require_verified_income'] ?? false), self::MONEY),
            self::locked('min_employment_years', 'Shortest time employed or in business (years)', 'integer', $rules['min_employment_years'] ?? null, self::MONEY),
            self::locked('missing_information_rule', 'When information is missing', 'choice', $rules['missing_information_rule'] ?? null, self::MONEY, [
                ['value' => 'provisional', 'label' => 'Assess as provisional'],
                ['value' => 'insufficient', 'label' => 'Treat as insufficient'],
            ]),
            self::summary('income_recognition', 'How much income counts', self::countOf(count((array) ($rules['income_recognition'] ?? [])), 'income source').' set', self::MONEY),
            self::summary('product_overrides', 'Product thresholds', self::countOf(count((array) ($rules['product_overrides'] ?? [])), 'product').' set', self::MONEY),
            self::summary('accepted_file_types', 'Accepted file types', self::listInWords((array) ($setting?->accepted_file_types ?? []))),
            $field(self::editable('max_upload_mb', 'Largest file (MB)', 'integer', $setting?->max_upload_mb, path: 'documents.max_upload_mb')),
            self::locked('retention_days', 'Keep files of declined or withdrawn applications for (days)', 'integer', $setting?->retention_days, self::DELETES_RECORDS),
            self::summary('document_types', 'Document types', self::countOf(count((array) ($setting?->document_types ?? [])), 'type')),
        ];

        foreach (self::MESSAGES as $name => $label) {
            $fields[] = self::locked('notifications_'.$name, 'Applicant messages: '.$label, 'boolean', (bool) ($notifications[$name] ?? false), self::MESSAGING);
        }

        $fields[] = self::locked('notifications_incomplete_reminder_after_days', 'Applicant messages: send the reminder after (days)', 'integer', $notifications['incomplete_reminder_after_days'] ?? null, self::MESSAGING);

        return $fields;
    }

    protected function form(): string
    {
        return UpdateOriginationSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        $this->settings->save($form->validated(), $by);
    }
}
