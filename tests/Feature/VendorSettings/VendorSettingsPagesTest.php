<?php

namespace Tests\Feature\VendorSettings;

use App\Http\Requests\Linda\UpdateLindaSettingsRequest;
use App\Models\CdaSetting;
use App\Models\CicSetting;
use App\Models\CreditScoringSetting;
use App\Models\ReminderSetting;
use App\Services\VendorSettings\Pages\LindaPage;
use App\Services\VendorSettings\Pages\SettingsPage;
use App\Services\VendorSettings\SiteRules;
use App\Services\VendorSettings\VendorSettingsChanges;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The settings pages through the channel (wave 3): each kind of field reads
 * and saves as the site's own page does, each page's form authorizes the user
 * the change is made as, and locked fields never change.
 */
class VendorSettingsPagesTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->linkOn();
    }

    public function test_an_editable_text_field_saves_and_clears_like_the_cic_page_while_cic_is_on(): void
    {
        config(['cic.enabled' => true]);

        $this->change([['key' => 'page.cic.institution_name', 'value' => 'BINHS Cooperative']])->assertOk();
        $this->assertSame('BINHS Cooperative', CicSetting::query()->orderBy('id')->value('institution_name'));

        $this->change([['key' => 'page.cic.contact_email', 'value' => 'not-an-email']])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.value']);
    }

    public function test_an_integer_field_follows_the_cda_pages_own_range(): void
    {
        $this->change([['key' => 'page.cda.annual_deadline_days', 'value' => 100]])->assertOk();
        $this->assertSame(100, (int) CdaSetting::current()->annual_deadline_days);

        $this->change([['key' => 'page.cda.annual_deadline_days', 'value' => -5]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.value']);
    }

    public function test_a_decimal_threshold_saves_without_rounding(): void
    {
        $byKey = $this->settingsByKey($this->crm('GET'));
        $rateKey = collect(array_keys($byKey))->first(fn (string $key) => str_starts_with($key, 'page.credit_scoring.') && $byKey[$key]['type'] === 'decimal');
        $this->assertNotNull($rateKey);

        $this->change([['key' => $rateKey, 'value' => '12.375']])->assertOk();

        $this->assertSame('12.375', $this->settingsByKey($this->crm('GET'))[$rateKey]['value']);
        $this->assertNotNull(CreditScoringSetting::query()->first());
    }

    public function test_each_page_form_authorizes_the_user_the_change_is_made_as(): void
    {
        $officer = $this->staffWithRole('loan_officer');

        $this->assertNull(SiteRules::run(UpdateLindaSettingsRequest::class, ['model' => 'claude-sonnet-5-5'], $officer), 'the form refuses a user without its permission');
        $this->assertNotNull(SiteRules::run(UpdateLindaSettingsRequest::class, ['model' => 'claude-sonnet-5-5'], $this->siteSuperAdmin()));

        $denied = app(LindaPage::class)->check(['model' => 'claude-sonnet-5-5'], $officer);
        $this->assertTrue($denied['denied']);
        $this->assertNull($denied['apply']);

        $allowed = app(LindaPage::class)->check(['model' => 'claude-sonnet-5-5'], $this->siteSuperAdmin());
        $this->assertFalse($allowed['denied']);
        $this->assertNotNull($allowed['apply']);
        $this->assertSame("The site's own page refuses this change for its super admin: edit it on the site.", VendorSettingsChanges::NOT_ALLOWED);
    }

    public function test_locked_and_summary_fields_never_change_from_the_crm(): void
    {
        $before = ReminderSetting::current()->sms_enabled;

        $this->change([['key' => 'page.reminders.sms_enabled', 'value' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key' => SettingsPage::MESSAGING]);
        $this->change([['key' => 'page.reminder_branches.branches', 'value' => 'x']])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key']);
        $this->change([['key' => 'page.origination.retention_days', 'value' => 30]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key' => SettingsPage::DELETES_RECORDS]);
        $this->change([['key' => 'page.portal.lockout_minutes', 'value' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['changes.0.key' => SettingsPage::SIGN_IN_SECURITY]);

        $this->assertSame($before, ReminderSetting::current()->sms_enabled);
    }

    public function test_money_and_rates_read_as_summaries_in_words(): void
    {
        $byKey = $this->settingsByKey($this->crm('GET'));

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
    }

    public function test_every_listed_field_has_a_known_type_and_a_reason_when_locked(): void
    {
        foreach ($this->crm('GET')->assertOk()->json('settings') as $row) {
            $this->assertContains($row['type'], ['boolean', 'integer', 'decimal', 'text', 'choice', 'date', 'summary'], $row['key']);

            if ($row['type'] === 'summary') {
                $this->assertFalse($row['editable'], $row['key']);
            }

            if ($row['type'] === 'choice') {
                $this->assertNotEmpty($row['options'], $row['key']);
            }

            if ($row['type'] === 'decimal') {
                $this->assertTrue($row['editable'], $row['key'].': decimal is for editable non-money numbers only');
            }
        }
    }
}
