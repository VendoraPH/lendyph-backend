<?php

namespace Tests\Feature\VendorSettings;

use App\Models\ModuleSwitch;
use App\Services\Amla\Foundation\AmlaMonitoring;
use App\Services\Linda\LindaIntent;
use App\Services\MenuVisibility\MenuModules;
use App\Services\Modules\FeatureSwitches;
use App\Services\ReceiptShareLinks\ReceiptShareLinks;
use LogicException;
use Tests\Feature\MenuVisibility\MenuVisibilityTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The runtime feature switches (Vendora Settings Link, wave 2, §8 and §9): no
 * row is on, a backend feature runs only while its deploy ceiling AND its
 * switch are on, the runtime call sites follow it, AMLA monitoring stays the
 * deploy's, and GET /api/modules serves the frontend's.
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

    public function test_the_optional_valid_id_ships_off_and_is_switched_on_per_site(): void
    {
        $switches = app(FeatureSwitches::class);

        $this->assertFalse($switches->enabled('member_valid_id_optional'), 'no row is off for this one');
        $this->assertFalse($switches->forFrontend()['member_valid_id_optional']);

        $this->assertSame(['member_valid_id_optional' => [false, true]], $switches->set(['member_valid_id_optional' => true], $this->superAdmin()));
        $this->assertTrue($switches->enabled('member_valid_id_optional'));
        $this->assertTrue($switches->forFrontend()['member_valid_id_optional']);

        $this->assertSame(['member_valid_id_optional' => [true, false]], $switches->set(['member_valid_id_optional' => false], $this->superAdmin()));
        $this->assertFalse($switches->enabled('member_valid_id_optional'));
    }

    public function test_linda_open_questions_stop_when_switched_off(): void
    {
        config(['linda.open_questions' => true]);
        $this->assertTrue(LindaIntent::openQuestionsOn());

        $this->switchOff('linda_open_questions');

        $this->assertFalse(LindaIntent::openQuestionsOn());
    }

    public function test_amla_monitoring_is_the_deploys_alone(): void
    {
        config(['amla.monitoring_enabled' => true]);
        ModuleSwitch::query()->create(['key' => 'amla_monitoring', 'enabled' => false, 'updated_by' => $this->superAdmin()->id]);

        $this->assertTrue(app(AmlaMonitoring::class)->enabled(), 'no switch row can turn it off');
        $this->assertArrayHasKey('amla_monitoring', FeatureSwitches::LOCKED);

        $this->expectException(LogicException::class);
        app(FeatureSwitches::class)->set(['amla_monitoring' => false], $this->superAdmin());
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
        config(['linda.open_questions' => false, 'receipt_share_links.enabled' => true, 'vendor_usage.enabled' => true]);
        $this->switchOff('fee_formulas');
        $this->switchOff('receipt_share_links');

        $features = $this->asToken($this->tokenFor($this->staffWithRole('loan_officer')), 'GET', '/api/modules')
            ->assertOk()->json('features');

        $this->assertSame(
            ['linda_open_questions', 'receipt_share_links', 'fee_formulas', 'penalty_configs', 'td_cash_reference', 'cash_pledge_reference', 'multi_branch', 'binhs_amortization', 'member_valid_id_optional', 'share_capital_import_journals', 'void_payment_password'],
            array_keys($features),
            'AMLA monitoring and the billing features are not the frontend\'s',
        );
        $this->assertFalse($features['share_capital_import_journals'], 'off until a site turns it on');
        $this->assertFalse($features['void_payment_password'], 'off until a site turns it on');
        $this->assertFalse($features['fee_formulas']);
        $this->assertFalse($features['linda_open_questions'], 'a backend feature reads its ceiling too');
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
