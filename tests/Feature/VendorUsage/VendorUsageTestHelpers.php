<?php

namespace Tests\Feature\VendorUsage;

use App\Models\BillableEvent;
use App\Models\Loan;
use App\Models\User;
use App\Models\VendorUsageSetting;
use App\Services\Billing\BillableEvents;
use App\Services\VendorUsage\VendorUsageSettings;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;

/**
 * The Vendora Billing Link (CRM sales wave S4) in tests: ledger rows written
 * through the real BillableEvents writer at chosen Manila times, the feed
 * switched on with a token, and feed calls made as the CRM (no sign-in, a
 * bearer usage token, a chosen address).
 */
trait VendorUsageTestHelpers
{
    protected const CRM_ADDRESS = '203.0.113.7';

    protected function superAdminUser(): User
    {
        return User::query()->where('username', 'super_admin')->firstOrFail();
    }

    /** The code switch on, the site's switch on, and a fresh token. */
    protected function feedOn(array $settings = []): string
    {
        config(['vendor_usage.enabled' => true, 'vendor_usage.site_host' => 'mcc.lendyph.com']);
        $service = app(VendorUsageSettings::class);
        $service->update(['enabled' => true] + $settings, $this->superAdminUser());

        return $service->issueToken($this->superAdminUser());
    }

    protected function setting(): VendorUsageSetting
    {
        return VendorUsageSetting::current();
    }

    /** A first release in Lendy at a Manila time; `$from` makes it a restructure's release. */
    protected function release(string $at, string $principal = '50000.00', ?Loan $from = null): BillableEvent
    {
        $this->travelTo(Carbon::parse($at, 'Asia/Manila'));
        $loan = Loan::factory()->create(['principal_amount' => $principal, 'source_loan_id' => $from?->id]);

        return app(BillableEvents::class)->recordRelease($loan);
    }

    /** A registered existing loan's charge at a Manila time. */
    protected function registration(string $at, string $principal = '12000.00'): BillableEvent
    {
        $this->travelTo(Carbon::parse($at, 'Asia/Manila'));
        $loan = Loan::factory()->create(['principal_amount' => $principal]);

        return app(BillableEvents::class)->recordRegistration($loan, BillableEvents::CHANNEL_QUICK_ENTRY);
    }

    protected function reversal(BillableEvent $charge, string $at): BillableEvent
    {
        $this->travelTo(Carbon::parse($at, 'Asia/Manila'));

        return app(BillableEvents::class)->reverse($charge);
    }

    /** A call as Vendora's CRM: no sign-in, the bearer value given, from `$address`. */
    protected function feed(string $uri, ?string $token, string $address = self::CRM_ADDRESS): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        return $token === null ? $this->getJson($uri) : $this->withToken($token)->getJson($uri);
    }

    protected function ref(BillableEvent $event): string
    {
        return hash_hmac('sha256', $event->event_type.':'.$event->loan_id, (string) $this->setting()->hmac_secret);
    }
}
