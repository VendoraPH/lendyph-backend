<?php

namespace App\Services\VendorSettings\Pages;

use App\Models\ReminderSetting;

/**
 * Loans → Reminders → Settings: every field decides whether, when or how
 * members are messaged, so each is locked; the SMS cost is money. The
 * providers' keys and secrets are never listed.
 */
final class RemindersPage extends SettingsPage
{
    public function key(): string
    {
        return 'reminders';
    }

    public function label(): string
    {
        return 'Reminders';
    }

    public function fields(): array
    {
        $setting = ReminderSetting::current();
        $time = fn (?string $value): ?string => $value === null ? null : substr($value, 0, 5);

        return [
            self::locked('enabled', 'Reminders are on', 'boolean', (bool) $setting->enabled, self::MESSAGING),
            self::locked('timezone', 'Timezone', 'text', $setting->timezone, self::MESSAGING),
            self::locked('default_send_time', 'Default send time', 'text', $time($setting->default_send_time), self::MESSAGING),
            self::locked('sms_enabled', 'Text messages', 'boolean', (bool) $setting->sms_enabled, self::MESSAGING),
            self::locked('email_enabled', 'Emails', 'boolean', (bool) $setting->email_enabled, self::MESSAGING),
            self::locked('contact_hours_start', 'Contact hours: from', 'text', $time($setting->contact_hours_start), self::MESSAGING),
            self::locked('contact_hours_end', 'Contact hours: until', 'text', $time($setting->contact_hours_end), self::MESSAGING),
            self::locked('max_attempts', 'Attempts per message', 'integer', $setting->maxAttempts(), self::MESSAGING),
            self::locked('retry_delay_minutes', 'Wait between attempts (minutes)', 'integer', $setting->retryDelayMinutes(), self::MESSAGING),
            self::locked('sms_provider', 'SMS provider', 'text', $setting->sms_provider, self::MESSAGING),
            self::locked('sms_sender_id', 'Sender ID', 'text', $setting->sms_sender_id, self::MESSAGING),
            self::summary('sms_cost_per_part', 'Cost per SMS part', $setting->sms_cost_per_part === null ? 'Not set' : self::pesos($setting->sms_cost_per_part), self::MONEY),
            self::locked('email_provider', 'Email provider', 'text', $setting->email_provider, self::MESSAGING),
            self::locked('email_sender_name', 'Sender name', 'text', $setting->email_sender_name, self::MESSAGING),
            self::locked('email_sender_email', 'Sender email', 'text', $setting->email_sender_email, self::MESSAGING),
            self::locked('email_reply_to', 'Reply-to (optional)', 'text', $setting->email_reply_to, self::MESSAGING),
            self::summary('payment_instructions', 'Payment instructions', self::setOrNot($setting->payment_instructions), self::MESSAGING),
        ];
    }
}
