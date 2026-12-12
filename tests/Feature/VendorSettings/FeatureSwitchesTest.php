<?php

namespace Tests\Feature\VendorSettings;

use App\Models\ModuleSwitch;
use App\Services\Amla\Foundation\AmlaMonitoring;
use App\Services\Linda\LindaIntent;
use App\Services\MenuVisibility\MenuModules;
use App\Services\Modules\FeatureSwitches;
use App\Services\ReceiptShareLinks\ReceiptShareLinks;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The runtime feature switches (Vendora Settings Link, wave 2): no row is on,
 * a backend feature runs only while its deploy ceiling AND its switch are on,
 * the three runtime call sites follow it, and GET /api/modules serves them.
 */
class FeatureSwitchesTest extends TestCase
{
    use MenuVisibilityTestHelpers, SetupLendyPH, VendorSettingsTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
    }

    private function switchOff(string $key): void
    {
        app(FeatureSwitches::class)->set([$key => false], $this->superAdmin());
    }

    public function test_no_row_is_on_and_the_effective_value_is_ceiling_and_switch(): void
    {
        $switches = app(FeatureSwitches::class);
        config(['linda.open_questions' => true]);

        $this->assertTrue($switches->switchOn('fee_formulas'));
        $this->assertTrue($switches->enabled('fee_formulas'));
        $this->assertTrue($switches->enabled('linda_open_questions'));

        config(['linda.open_questions' => false]);
        $this->assertFalse($switches->enabled('linda_open_questions'), 'the deploy ceiling wins');
        $this->assertTrue($switches->switchOn('linda_open_questions'));

        config(['linda.open_questions' => true]);
        $this->switchOff('linda_open_questions');
        $this->assertFalse($switches->enabled('linda_open_questions'));
        $this->assertFalse((bool) ModuleSwitch::query()->where('key', 'linda_open_questions')->value('enabled'));
    }

    public function test_set_writes_only_what_changes_and_reports_old_and_new(): void
    {
        $switches = app(FeatureSwitches::class);

        $this->assertSame(['fee_formulas' => [true, false]], $switches->set(['fee_formulas' => false, 'penalty_configs' => true], $this->superAdmin()));
        $this->assertSame(1, ModuleSwitch::query()->count());
        $this->assertSame([], $switches->set(['fee_formulas' => false], $this->superAdmin()));
    }

    public function test_linda_open_questions_stop_when_switched_off(): void
    {
        config(['linda.open_questions' => true]);
        $this->assertTrue(LindaIntent::openQuestionsOn());

        $this->switchOff('linda_open_questions');

        $this->assertFalse(LindaIntent::openQuestionsOn());
    }

    public function test_amla_monitoring_stops_when_switched_off(): void
    {
        config(['amla.monitoring_enabled' => true]);
        $this->assertTrue(app(AmlaMonitoring::class)->enabled());

        $this->switchOff('amla_monitoring');

        $this->assertFalse(app(AmlaMonitoring::class)->enabled());
    }

    public function test_receipt_share_links_stop_when_switched_off(): void
    {
        config(['receipt_share_links.enabled' => true, 'trustedproxy.proxy_secret' => str_repeat('s', 64)]);
        $this->assertTrue(app(ReceiptShareLinks::class)->enabled());

        $this->switchOff('receipt_share_links');

        $this->assertFalse(app(ReceiptShareLinks::class)->enabled());
    }

    public function test_modules_serves_every_editable_feature_to_signed_in_staff(): void
    {
        config(['linda.open_questions' => false, 'amla.monitoring_enabled' => true, 'receipt_share_links.enabled' => true]);
        $this->switchOff('fee_formulas');
        $this->switchOff('receipt_share_links');

        $features = $this->asToken($this->tokenFor($this->staffWithRole('loan_officer')), 'GET', '/api/modules')
            ->assertOk()->json('features');

        $this->assertSame(array_keys(FeatureSwitches::EDITABLE), array_keys($features));
        $this->assertFalse($features['fee_formulas']);
        $this->assertFalse($features['linda_open_questions'], 'a backend feature reads its ceiling too');
        $this->assertTrue($features['amla_monitoring']);
        $this->assertFalse($features['receipt_share_links']);
        $this->assertTrue($features['penalty_configs']);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/modules')->assertUnauthorized();
    }

    public function test_modules_stays_open_while_every_menu_is_hidden(): void
    {
        $this->hideModules(MenuModules::keys());

        $this->asToken($this->tokenFor($this->superAdmin()), 'GET', '/api/modules')->assertOk()->assertJsonStructure(['features']);
    }
}
