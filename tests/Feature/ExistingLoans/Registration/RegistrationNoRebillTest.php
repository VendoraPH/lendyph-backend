<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\BillableEvent;
use App\Models\Loan;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * A registered existing loan is billed once, at registration (plan §4, D6, D7).
 * Every later edit through the app's own paths (a balance adjustment, a term
 * extension, a one-month extension, a restructure applied in place, a
 * restructure application, a payment, and a quick-entry resend under the same
 * Idempotency-Key) adds no billable event and leaves the one charge unchanged.
 */
class RegistrationNoRebillTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_a_balance_adjustment_adds_no_billable_event(): void
    {
        $loan = $this->registered();
        $charge = $this->soleCharge($loan, 'wizard');

        $this->applyAdjustment($loan, 'balance_adjustment', ['target_principal_balance' => 1500]);

        $this->assertNoRebill($charge, 'A balance adjustment');
    }

    public function test_a_term_extension_adds_no_billable_event(): void
    {
        $loan = $this->registered();
        $charge = $this->soleCharge($loan, 'wizard');

        $this->applyAdjustment($loan, 'term_extension', ['additional_terms' => 2]);

        $this->assertNoRebill($charge, 'A term extension');
    }

    public function test_a_one_month_extension_adds_no_billable_event(): void
    {
        // Only a loan agreed for one month extends (POST /loans/{loan}/extend):
        // ₱10,000.00 for one month from Nov 20, nothing paid yet.
        $loan = Loan::query()->findOrFail($this->saveEntry([
            'external_loan_no' => 'MCC-0101',
            'term_in_months' => 1,
            'date_released' => '2026-11-20',
            'principal_balance' => '10000.00',
            'interest_balance' => '300.00',
        ])->assertCreated()->json('data.id'));
        $this->assertTrue($loan->isOneMonthTerm());
        $charge = $this->soleCharge($loan, 'quick_entry');

        $this->postJson("/api/loans/{$loan->id}/extend", ['interest_option' => 'defer'])->assertOk();

        $this->assertNoRebill($charge, 'A one-month extension');
    }

    public function test_a_restructure_applied_in_place_adds_no_billable_event(): void
    {
        $loan = $this->registered();
        $charge = $this->soleCharge($loan, 'wizard');

        $this->applyAdjustment($loan, 'restructure', ['term' => 12]);

        $this->assertNoRebill($charge, 'A restructure adjustment');
    }

    public function test_a_restructure_application_adds_no_billable_event(): void
    {
        $loan = $this->registered();
        $charge = $this->soleCharge($loan, 'wizard');

        $newId = $this->postJson("/api/loans/{$loan->id}/restructure", [
            'borrower_id' => $loan->borrower_id,
            'loan_product_id' => $loan->loan_product_id,
            'principal_amount' => 2000,
            'start_date' => now()->toDateString(),
            'remarks' => 'Reschedule the remaining principal',
        ])->assertCreated()->json('data.id');

        $this->assertSame($loan->id, (int) Loan::query()->whereKey($newId)->value('source_loan_id'));
        $this->assertNoRebill($charge, 'A restructure application');
    }

    public function test_a_payment_adds_no_billable_event(): void
    {
        $loan = $this->registered();
        $charge = $this->soleCharge($loan, 'wizard');

        // After the as-of date, which no payment may fall on or before.
        $this->travelTo(now()->addDays(3));
        $this->postJson("/api/loans/{$loan->id}/repayments", [
            'payment_date' => now()->toDateString(),
            'amount_paid' => 1360,
            'method' => 'cash',
        ])->assertCreated();

        $this->assertNoRebill($charge, 'A payment');
    }

    public function test_a_quick_entry_resent_with_the_same_idempotency_key_adds_no_billable_event(): void
    {
        $key = (string) Str::uuid();

        $first = $this->postJson('/api/existing-loans', $this->entry(), ['Idempotency-Key' => $key])
            ->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $loan = Loan::query()->findOrFail($first->json('data.id'));
        $charge = $this->soleCharge($loan, 'quick_entry');

        $again = $this->postJson('/api/existing-loans', $this->entry(), ['Idempotency-Key' => $key])
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($loan->id, $again->json('data.id'));
        $this->assertNoRebill($charge, 'A quick-entry replay');
    }

    /**
     * The registration's one charge, at the ₱20.00 list price, as stored.
     *
     * @return array<string, mixed>
     */
    private function soleCharge(Loan $loan, string $channel): array
    {
        $event = BillableEvent::query()->sole();

        $this->assertSame('existing_loan_registration', $event->event_type);
        $this->assertSame('charge', $event->entry);
        $this->assertSame($channel, $event->channel);
        $this->assertSame($loan->id, $event->loan_id);
        $this->assertSame(2000, $event->list_amount_centavos);

        return $event->getAttributes();
    }

    /** @param  array<string, mixed>  $charge  soleCharge()'s row */
    private function assertNoRebill(array $charge, string $edit): void
    {
        $this->assertSame(1, BillableEvent::query()->count(), "{$edit} added a billable event.");
        $this->assertSame($charge, BillableEvent::query()->sole()->getAttributes(), "{$edit} changed the registration charge.");
    }

    /** @param  array<string, mixed>  $newValues */
    private function applyAdjustment(Loan $loan, string $type, array $newValues): void
    {
        $id = $this->postJson("/api/loans/{$loan->id}/adjustments", [
            'adjustment_type' => $type,
            'new_values' => $newValues,
        ])->assertCreated()->json('data.id');

        $this->patchJson("/api/loan-adjustments/{$id}/approve")->assertOk();
        $this->patchJson("/api/loan-adjustments/{$id}/apply")->assertOk();
    }
}
