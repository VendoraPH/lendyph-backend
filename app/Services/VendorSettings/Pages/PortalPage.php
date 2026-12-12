<?php

namespace App\Services\VendorSettings\Pages;

use App\Http\Requests\PortalAdmin\UpdatePortalSettingsRequest;
use App\Models\PortalSetting;
use App\Models\User;
use App\Services\Portal\PortalSettings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Settings → Member Portal. Turning the portal on (which opens it to members'
 * invites) and the one-time password by text message can message members;
 * withdrawal payout methods and holds move money; the long texts and the
 * lists are summaries. The portal's name, support contact, sign-in limits and
 * code lifetimes are editable, by the page's own ranges.
 */
final class PortalPage extends SettingsPage
{
    private const NUMBERS = [
        'session_minutes' => 'Session length (minutes)',
        'idle_minutes' => 'Sign out after idle (minutes)',
        'max_login_attempts' => 'Wrong passwords before a lockout',
        'lockout_minutes' => 'Lockout (minutes)',
        'hard_lock_after' => 'Lockouts in a day before staff must unlock',
        'password_min_length' => 'Shortest password (characters)',
        'activation_code_hours' => 'Activation code lasts (hours)',
        'reset_code_hours' => 'Password reset code lasts (hours)',
    ];

    private const WITHDRAWAL_METHODS = ['cash_pickup' => 'Cash pickup', 'bank_transfer' => 'Bank transfer', 'gcash' => 'GCash'];

    public function __construct(private readonly PortalSettings $settings) {}

    public function key(): string
    {
        return 'portal';
    }

    public function label(): string
    {
        return 'Member Portal';
    }

    public function fields(): array
    {
        $setting = PortalSetting::query()->orderBy('id')->first();
        $features = $setting === null ? array_fill_keys(PortalSetting::FEATURES, true) : $this->settings->features($setting);
        $editable = $setting !== null;
        $field = fn (array $row): array => $editable ? $row : [...$row, 'editable' => false];

        $fields = [
            self::locked('enabled', 'Member Portal is on', 'boolean', (bool) $setting?->enabled, self::MESSAGING),
            $field(self::editable('portal_name', 'Portal name', 'text', $setting?->portal_name)),
            self::summary('welcome_message', 'Welcome message (optional)', self::setOrNot($setting?->welcome_message)),
            $field(self::editable('support_contact', 'Support contact (optional)', 'text', $setting?->support_contact, nullable: true)),
            self::summary('payment_instructions', 'How to pay (optional)', self::setOrNot($setting?->payment_instructions)),
        ];

        foreach (self::NUMBERS as $name => $label) {
            $fields[] = $field(self::editable($name, $label, 'integer', $setting === null ? null : (int) $setting->{$name}));
        }

        $methods = array_map(fn (string $method): string => self::WITHDRAWAL_METHODS[$method] ?? $method, (array) ($setting?->withdrawal_methods ?? PortalSetting::WITHDRAWAL_METHODS));

        return [
            ...$fields,
            self::locked('otp_required', 'Ask for a one-time password by text message', 'boolean', (bool) $setting?->otp_required, self::MESSAGING),
            self::summary('features', 'Portal features', count(array_filter($features)).' of '.count($features).' on'),
            self::summary('dashboard_cards', 'Dashboard cards', self::countOf(count((array) ($setting?->dashboard_cards ?? PortalSetting::DASHBOARD_CARDS)), 'card')),
            self::summary('withdrawal_methods', 'Withdrawal payout methods', self::listInWords($methods), self::MONEY),
            self::locked('withdrawal_hold_days', 'Withdrawal request holds money for (days)', 'integer', $setting === null ? null : (int) $setting->withdrawal_hold_days, self::MONEY),
            $field(self::editable('request_expiry_days', 'Other requests expire after (days)', 'integer', $setting === null ? null : (int) $setting->request_expiry_days)),
        ];
    }

    protected function form(): string
    {
        return UpdatePortalSettingsRequest::class;
    }

    protected function save(FormRequest $form, User $by): void
    {
        $this->settings->save($form->validated(), $by);
    }
}
