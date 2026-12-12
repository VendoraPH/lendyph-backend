<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\BillableEvent;
use App\Models\Loan;
use App\Services\Billing\BillableEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Plan §7.1, billing test 15 (§4, D6, D7): one ₱20.00 event per registration in
 * the registration month (Manila); drafts, edits and regenerations add none; a
 * void appends a linked reversal; the quick entry and a release record theirs.
 */
class RegistrationBillingTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations('2026-12-31 23:30');
    }

    public function test_exactly_one_registration_event_in_the_registration_month_and_drafts_add_none(): void
    {
        $id = $this->draft();
        // An edit regenerates and still bills nothing.
        $this->step($id, 'details', $this->details(['purpose' => 'Store stock']))->assertOk();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->assertSame(0, BillableEvent::query()->count());

        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $event = BillableEvent::query()->sole();
        $this->assertSame('existing_loan_registration', $event->event_type);
        $this->assertSame('wizard', $event->channel);
        $this->assertSame($loan->id, $event->loan_id);
        $this->assertSame('EXST-00001', $event->loan_display_number);
        $this->assertSame('2026-12', $event->billing_period);
        $this->assertSame(2000, $event->list_amount_centavos);
        $this->assertSame('PHP', $event->currency);
        $this->assertNull($event->reverses_event_id);
        $this->assertTrue(Str::isUuid($event->uuid));
    }

    public function test_a_void_appends_a_linked_reversal_and_events_are_append_only(): void
    {
        $loan = $this->registered();
        $event = BillableEvent::query()->sole();
        $events = app(BillableEvents::class);

        $reversal = $events->reverse($event);

        $this->assertSame($event->id, $reversal->reverses_event_id);
        $this->assertSame('existing_loan_registration', $reversal->event_type);
        $this->assertSame(-2000, $reversal->list_amount_centavos);
        $this->assertSame($loan->id, $reversal->loan_id);
        $this->assertSame(2, BillableEvent::query()->count());

        // Reversing twice answers the same reversal, never a second one.
        $this->assertSame($reversal->id, $events->reverse($event)->id);
        $this->assertSame(2, BillableEvent::query()->count());

        $this->expectException(LogicException::class);
        $event->update(['list_amount_centavos' => 0]);
    }

    public function test_the_fee_comes_from_config_and_the_quick_entry_and_releases_record_their_own(): void
    {
        config(['existing_loans.registration_fee' => '0.00']);
        $this->registered();
        $this->assertSame(0, BillableEvent::query()->where('channel', 'wizard')->sole()->list_amount_centavos);

        // The quick entry is an Existing Loans registration too.
        $quick = $this->saveEntry(['external_loan_no' => 'QE-0001'])->assertCreated()->json('data.id');
        $this->assertSame('quick_entry', BillableEvent::query()->where('loan_id', $quick)->sole()->channel);

        // A first release in Lendy records a `loan_release` event, priced by the CRM.
        $released = $this->createReleasedLoan();
        $release = BillableEvent::query()->where('loan_id', $released->id)->sole();
        $this->assertSame('loan_release', $release->event_type);
        $this->assertSame(0, $release->list_amount_centavos);
        $this->assertSame($released->loan_account_number, $release->loan_display_number);
        $this->assertSame(Carbon::now()->format('Y-m'), $release->billing_period);
    }
}
