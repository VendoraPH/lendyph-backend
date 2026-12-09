<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AmortizationSchedule;
use App\Models\Borrower;
use App\Models\Document;
use App\Models\Loan;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * The Review step's periods are exactly the rows Confirm & Save writes, with
 * the documented adjustments restated on the open periods; and a voided
 * registration's list row owes nothing.
 */
class RegistrationReviewAndListRowsTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    private function ledgerCard(): Document
    {
        return Document::query()->create([
            'documentable_type' => Borrower::class,
            'documentable_id' => $this->member->id,
            'type' => 'other',
            'label' => 'Ledger card',
            'file_path' => 'documents/ledger-card.pdf',
            'original_filename' => 'ledger-card.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by' => $this->admin->id,
        ]);
    }

    private function adjust(int $id, string $component, string $recorded): void
    {
        $this->postJson("/api/existing-loans/registrations/{$id}/adjustments", [
            'component' => $component,
            'recorded' => $recorded,
            'reason' => 'The ledger card differs from the schedule; card attached.',
            'document_id' => $this->ledgerCard()->id,
        ])->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    private static function comparable(array $row): array
    {
        return [
            'period_number' => (string) $row['period_number'],
            'due_date' => substr((string) $row['due_date'], 0, 10),
            'principal_due' => number_format((float) $row['principal_due'], 2, '.', ''),
            'interest_due' => number_format((float) $row['interest_due'], 2, '.', ''),
            'penalty_due' => number_format((float) ($row['penalty_due'] ?? $row['penalty_amount']), 2, '.', ''),
            'principal_paid' => number_format((float) $row['principal_paid'], 2, '.', ''),
            'interest_paid' => number_format((float) $row['interest_paid'], 2, '.', ''),
            'penalty_paid' => number_format((float) $row['penalty_paid'], 2, '.', ''),
            'remaining_balance' => number_format((float) $row['remaining_balance'], 2, '.', ''),
            'status' => (string) $row['status'],
        ];
    }

    public function test_the_review_periods_equal_the_saved_rows_with_an_upward_principal_and_a_downward_interest_adjustment(): void
    {
        $id = $this->draft();
        $this->adjust($id, 'principal', '2100.00');
        $this->adjust($id, 'interest', '700.00');
        $this->reconcile($id, ['principal' => '2100.00', 'interest' => '700.00', 'penalty' => '0.00', 'insurance' => '0.00'])->assertOk();

        $preview = $this->preview($id)->assertOk()->json('data');
        $this->assertSame('2100.00', $preview['figures']['outstanding_principal']);
        $this->assertSame('700.00', $preview['figures']['outstanding_interest']);

        $previewed = array_map(self::comparable(...), $preview['periods']);

        // The two open periods carry the restated figures, not the contract's
        // ₱1,000.00 and ₱360.00.
        $open = array_values(array_filter($previewed, static fn (array $row): bool => $row['status'] !== 'paid'));
        $this->assertCount(2, $open);
        $this->assertSame('2100.00', number_format(array_sum(array_column($open, 'principal_due')), 2, '.', ''));
        $this->assertSame('700.00', number_format(array_sum(array_column($open, 'interest_due')), 2, '.', ''));
        $this->assertNotSame(['1000.00', '1000.00'], array_column($open, 'principal_due'));

        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $saved = AmortizationSchedule::query()->where('loan_id', $loan->id)->orderBy('period_number')->get()
            ->map(fn (AmortizationSchedule $row): array => self::comparable([
                ...$row->getAttributes(),
                'due_date' => $row->due_date->toDateString(),
            ]))->all();

        $this->assertSame($previewed, $saved);
    }

    public function test_a_voided_registrations_row_owes_nothing(): void
    {
        $loan = $this->registered();

        $row = $this->getJson('/api/existing-loans/registrations?status=registered')->assertOk()->json('data.0');
        $this->assertSame('2720.00', $row['total_outstanding']);

        $this->patchJson("/api/loans/{$loan->id}/void")->assertOk();

        $row = $this->getJson('/api/existing-loans/registrations?status=voided')->assertOk()->json('data.0');
        $this->assertSame('voided', $row['status']);
        $this->assertNull($row['total_outstanding']);
        $this->assertSame($loan->id, $row['loan']['id']);
    }
}
