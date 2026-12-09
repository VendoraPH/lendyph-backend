<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\Borrower;
use App\Models\Document;
use App\Models\ExistingLoanAdjustment;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Plan §7.1, reconciliation tests 7–8 (§3.4): confirmation needs every
 * component to match the record, or a documented adjustment by an
 * `existing_loans:reconcile` holder.
 */
class RegistrationReconciliationTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_it_blocks_confirmation_on_an_unexplained_difference_and_names_each_component(): void
    {
        $id = $this->draft();

        // Not reconciled yet: nothing to confirm.
        $this->confirm($id)->assertUnprocessable()
            ->assertJsonPath('errors.recorded.0', 'Compare the balances with your record on the Reconciliation step before saving.');

        $response = $this->reconcile($id, ['principal' => '2100.00', 'interest' => '700.00', 'penalty' => '0.00', 'insurance' => '0.00'])
            ->assertUnprocessable();

        $response->assertJsonPath('message', 'These balances don\'t match your record: Principal Balance, Unpaid Interest.');
        $this->assertSame('Principal Balance: Lendy works out ₱2,000.00, your record shows ₱2,100.00 (a difference of ₱100.00). Correct the payments or schedule, or add a documented adjustment.', $response->json('errors')['recorded.principal'][0]);
        $this->assertSame('Unpaid Interest: Lendy works out ₱720.00, your record shows ₱700.00 (a difference of -₱20.00). Correct the payments or schedule, or add a documented adjustment.', $response->json('errors')['recorded.interest'][0]);
        $this->assertArrayNotHasKey('recorded.penalty', $response->json('errors'));

        $this->confirm($id)->assertUnprocessable();

        $this->reconcile($id, $this->matchingRecord())->assertOk()->assertJsonPath('data.confirmed', true);

        $components = $this->preview($id)->json('data.reconciliation.components');
        $this->assertSame(['principal', 'interest', 'penalty', 'insurance'], array_column($components, 'component'));
        $this->assertSame(['0.00', '0.00', '0.00', '0.00'], array_column($components, 'difference'));

        // Any later change to a step needs the balances compared again.
        $this->step($id, 'payments', ['payments' => $this->onTimePayments(9), 'penalties' => []])->assertOk();
        $this->preview($id)->assertJsonPath('data.reconciliation.confirmed', false);
    }

    public function test_a_documented_adjustment_by_a_reconcile_holder_clears_it_and_without_the_permission_it_is_403(): void
    {
        $id = $this->draft();
        $document = $this->memberDocument($this->member);
        $body = [
            'component' => 'principal',
            'recorded' => '2100.00',
            'reason' => 'Ledger card shows a ₱100.00 charge never posted to the schedule.',
            'document_id' => $document->id,
        ];

        $clerk = $this->staffWith(['existing_loans:view', 'existing_loans:create', 'loans:create', 'borrowers:view'], [$this->branch->id]);
        $this->actingAs($clerk);
        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", $body)
            ->assertForbidden()
            ->assertJsonPath('message', 'Adding a reconciliation adjustment needs the permission to reconcile existing loans.');

        $this->actingAs($this->admin);

        // The reason and the document are required.
        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [...$body, 'reason' => 'short', 'document_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason', 'document_id']);

        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", $body)
            ->assertCreated()
            ->assertJsonPath('data.component', 'principal')
            ->assertJsonPath('data.computed', '2000.00')
            ->assertJsonPath('data.recorded', '2100.00')
            ->assertJsonPath('data.difference', '100.00');

        $adjustment = ExistingLoanAdjustment::query()->where('registration_id', $id)->sole();
        $this->assertSame($this->admin->id, $adjustment->approved_by);

        $this->reconcile($id, [...$this->matchingRecord(), 'principal' => '2100.00'])->assertOk();

        $preview = $this->preview($id)->assertOk();
        $this->assertSame('2100.00', $preview->json('data.figures.outstanding_principal'));
        $this->assertSame('2000.00', $preview->json('data.computed_before_adjustments.outstanding_principal'));
        $this->assertTrue($preview->json('data.reconciliation.confirmed'));
    }

    private function memberDocument(Borrower $member): Document
    {
        return Document::query()->create([
            'documentable_type' => Borrower::class,
            'documentable_id' => $member->id,
            'type' => 'other',
            'label' => 'Ledger card',
            'file_path' => 'documents/ledger-card.pdf',
            'original_filename' => 'ledger-card.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by' => $this->admin->id,
        ]);
    }
}
