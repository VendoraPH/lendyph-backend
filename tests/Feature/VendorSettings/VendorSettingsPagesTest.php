<?php

namespace Tests\Feature\VendorSettings;

use App\Models\BrandingSetting;
use App\Models\CdaSetting;
use App\Models\CreditScoringSetting;
use App\Models\ReminderSetting;
use App\Services\VendorSettings\Pages\SettingsPage;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The settings pages through the channel (wave 3): each kind of field reads
 * and saves as the site's own page does.
 */
class VendorSettingsPagesTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        config(['cache.default' => 'database']);
        $this->token = $this->linkOn();
    }

    public function test_an_editable_text_field_saves_and_clears_like_the_branding_page(): void
    {
        $this->change($this->token, [['key' => 'page.branding.organization_address', 'value' => 'Poblacion, Bohol']])->assertOk();
        $this->assertSame('Poblacion, Bohol', BrandingSetting::current()->organization_address);

        $this->change($this->token, [['key' => 'page.branding.organization_address', 'value' => null]])->assertOk();
        $this->assertNull(BrandingSetting::current()->fresh()->organization_address);
    }

    public function test_an_integer_field_follows_the_cda_pages_own_range(): void
    {
        $this->change($this->token, [['key' => 'page.cda.annual_deadline_days', 'value' => 100]])->assertOk();
        $this->assertSame(100, (int) CdaSetting::current()->annual_deadline_days);

        $this->change($this->token, [['key' => 'page.cda.annual_deadline_days', 'value' => -5]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.value']);
    }

    public function test_a_decimal_rate_saves_without_rounding(): void
    {
        $byKey = $this->settingsByKey($this->crm('GET', $this->token));
        $rateKey = collect(array_keys($byKey))->first(fn (string $key) => str_starts_with($key, 'page.credit_scoring.') && $byKey[$key]['type'] === 'decimal');
        $this->assertNotNull($rateKey);

        $this->change($this->token, [['key' => $rateKey, 'value' => '12.375']])->assertOk();

        $this->assertSame('12.375', $this->settingsByKey($this->crm('GET', $this->token))[$rateKey]['value']);
        $this->assertNotNull(CreditScoringSetting::query()->first());
    }

    public function test_locked_and_summary_fields_never_change_from_the_crm(): void
    {
        $before = ReminderSetting::current()->sms_enabled;

        $this->change($this->token, [['key' => 'page.reminders.sms_enabled', 'value' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key' => SettingsPage::MESSAGING]);
        $this->change($this->token, [['key' => 'page.reminder_branches.branches', 'value' => 'x']])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key']);

        $this->assertSame($before, ReminderSetting::current()->sms_enabled);
    }

    public function test_money_and_rates_read_as_summaries_in_words(): void
    {
        $byKey = $this->settingsByKey($this->crm('GET', $this->token));

        foreach ([
            'page.cda.asset_class_micro' => '₱3,000,000.00',
            'page.cda.asset_class_medium' => '₱100,000,000.00',
            'page.dashboard.control_difference_above' => '₱0.00',
        ] as $key => $words) {
            $this->assertSame('summary', $byKey[$key]['type'], $key);
            $this->assertSame($words, $byKey[$key]['value'], $key);
            $this->assertFalse($byKey[$key]['editable'], $key);
            $this->assertSame(SettingsPage::MONEY, $byKey[$key]['locked_reason'], $key);
        }

        $this->assertSame('summary', $byKey['page.origination.max_dti']['type']);
        $this->assertMatchesRegularExpression('/^(—|\d+(\.\d+)?%)$/u', $byKey['page.origination.max_dti']['value']);

        $this->change($this->token, [['key' => 'page.cda.asset_class_micro', 'value' => '2500000']])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key' => SettingsPage::MONEY]);
    }

    public function test_every_listed_field_has_a_known_type_and_a_reason_when_locked(): void
    {
        $rows = $this->crm('GET', $this->token)->assertOk()->json('settings');

        foreach ($rows as $row) {
            $this->assertContains($row['type'], ['boolean', 'integer', 'decimal', 'text', 'choice', 'date', 'summary'], $row['key']);

            if ($row['type'] === 'summary') {
                $this->assertFalse($row['editable'], $row['key']);
            }

            if ($row['type'] === 'choice') {
                $this->assertNotEmpty($row['options'], $row['key']);
            }

            if ($row['type'] === 'decimal') {
                $this->assertTrue($row['editable'], $row['key'].': decimal is for editable non-money numbers only');

                if ($row['value'] !== null) {
                    $this->assertIsString($row['value'], $row['key']);
                }
            }
        }
    }
}
