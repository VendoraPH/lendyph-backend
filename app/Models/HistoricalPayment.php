<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A payment a registered existing loan received before Lendy (plan §2.3, D2):
 * the cooperative's own receipt, with the parts the release engine's replay
 * allocated it to. Never a `repayments` row, so no cash, collection, income or
 * AMLA figure counts it. Written once at registration and never changed:
 * corrections go through the loan's adjustments.
 *
 * @property int $id
 * @property int $loan_id
 * @property int $registration_id
 * @property int $sequence
 * @property Carbon $payment_date
 * @property string $amount
 * @property string $method
 * @property string|null $reference_number
 * @property string|null $remarks
 * @property string $principal_applied
 * @property string $interest_applied
 * @property string $penalty_applied
 * @property string $insurance_applied
 * @property string $overpayment
 * @property list<array{period_number: int, principal: string, interest: string, penalty: string}> $allocations
 */
class HistoricalPayment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'loan_id',
        'registration_id',
        'sequence',
        'payment_date',
        'amount',
        'method',
        'reference_number',
        'remarks',
        'principal_applied',
        'interest_applied',
        'penalty_applied',
        'insurance_applied',
        'overpayment',
        'allocations',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'principal_applied' => 'decimal:2',
            'interest_applied' => 'decimal:2',
            'penalty_applied' => 'decimal:2',
            'insurance_applied' => 'decimal:2',
            'overpayment' => 'decimal:2',
            'allocations' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A historical payment is never changed; correct the loan through its adjustments.'));
        static::deleting(fn () => throw new LogicException('A historical payment is never deleted; correct the loan through its adjustments.'));
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }
}
