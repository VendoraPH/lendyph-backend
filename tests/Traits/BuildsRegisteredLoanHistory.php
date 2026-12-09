<?php

namespace Tests\Traits;

use App\Models\Borrower;
use App\Models\Document;
use App\Models\Loan;

/**
 * A registered existing loan with a history that touches every Ledger line
 * (Existing Loans plan §6.1): an unpaid insurance premium, a recorded late
 * penalty, a late payment, missed periods and two documented reconciliation
 * adjustments.
 *
 * The default loan of BuildsRegistrations (₱12,000.00 at 3% a month, 12
 * monthly periods of ₱1,000.00 principal and ₱360.00 interest from Feb 15,
 * 2026), with a ₱240.00 premium left unpaid at release, and:
 *  - Feb 15: ₱1,600.00 cash, OR-1001: the premium, then period 1;
 *  - Mar 19: a ₱50.00 penalty recorded on period 2;
 *  - Apr 10: ₱1,410.00 GCash, GC-77: period 2 with its penalty, 26 days late;
 *  - May 20: ₱1,360.00 cash, OR-1003: period 3, 35 days late;
 *  - periods 4 to 10 never paid before the as-of date, Dec 9, 2026.
 * The replay leaves ₱9,000.00 principal and ₱3,240.00 interest owed. The
 * cooperative's record shows ₱9,100.00 principal and a ₱30.00 penalty, so two
 * documented adjustments: penalty +₱30.00, then principal +₱100.00.
 */
trait BuildsRegisteredLoanHistory
{
    use BuildsRegistrations;

    /** The registered loan's opening position: what it owes after registration. */
    protected const OPENING = ['principal' => 910000, 'interest' => 324000, 'penalty' => 3000, 'insurance' => 0];

    protected const HISTORICAL_PAID = 437000;

    protected function registeredWithHistory(): Loan
    {
        $id = $this->draft(
            payments: [
                ['payment_date' => '2026-02-15', 'amount' => '1600.00', 'method' => 'cash', 'reference_number' => 'OR-1001'],
                ['payment_date' => '2026-04-10', 'amount' => '1410.00', 'method' => 'gcash', 'reference_number' => 'GC-77'],
                ['payment_date' => '2026-05-20', 'amount' => '1360.00', 'method' => 'cash', 'reference_number' => 'OR-1003'],
            ],
            penalties: [
                ['period_number' => 2, 'charged_on' => '2026-03-19', 'amount' => '50.00', 'remarks' => 'Late charge per ledger card'],
            ],
            fees: [
                ['name' => 'Insurance Premium', 'type' => 'insurance_premium', 'amount' => '240.00', 'status' => 'unpaid'],
            ],
        );

        $this->adjust($id, 'penalty', '30.00');
        $this->adjust($id, 'principal', '9100.00');

        $this->reconcile($id, ['principal' => '9100.00', 'interest' => '3240.00', 'penalty' => '30.00', 'insurance' => '0.00'])->assertOk();

        return Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
    }

    protected function adjust(int $registrationId, string $component, string $recorded): void
    {
        $this->postJson("/api/existing-loans/registrations/{$registrationId}/adjustments", [
            'component' => $component,
            'recorded' => $recorded,
            'reason' => 'The ledger card shows a different balance for this part.',
            'document_id' => $this->ledgerCard($this->member)->id,
        ])->assertCreated();
    }

    protected function ledgerCard(Borrower $member): Document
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

    protected function centavos(mixed $pesos): int
    {
        return (int) round((float) $pesos * 100);
    }
}
