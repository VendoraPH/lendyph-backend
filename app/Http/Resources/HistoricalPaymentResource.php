<?php

namespace App\Http\Resources;

use App\Models\HistoricalPayment;
use App\Services\LoanLedgerService;
use App\Services\PaidBeforeLendy;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A registered existing loan's payment from before Lendy (plan §2.3, §6.1),
 * as the loan's Payment History lists it: its own date, amount, method and
 * reference, and the parts the release engine's replay allocated it to. Never
 * a receipt, so it has no receipt number and no void.
 *
 * @mixin HistoricalPayment
 */
class HistoricalPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'historical' => true,
            'label' => LoanLedgerService::RECORDED_AT_REGISTRATION,
            'sequence' => $this->sequence,
            'payment_date' => $this->payment_date->toDateString(),
            'amount' => $this->amount,
            'method' => $this->method,
            'method_label' => ReportService::paymentMethodLabel($this->method),
            'reference_number' => $this->reference_number,
            'remarks' => $this->remarks,
            'principal_applied' => $this->principal_applied,
            'interest_applied' => $this->interest_applied,
            'penalty_applied' => $this->penalty_applied,
            'insurance_applied' => $this->insurance_applied,
            // On a Share Capital Build-Up loan what the payment left over is
            // its recorded build-up (credited to nothing, posting nothing),
            // never an overpayment.
            ...array_map(
                static fn (int $centavos): string => number_format($centavos / 100, 2, '.', ''),
                PaidBeforeLendy::excessOf($this->loan, $this->resource),
            ),
            'allocations' => $this->allocations,
        ];
    }
}
