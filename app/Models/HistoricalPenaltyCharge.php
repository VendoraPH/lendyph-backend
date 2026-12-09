<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A penalty the cooperative's record shows on a registered existing loan's
 * period before Lendy (plan §2.4, D5). Laid on the period's penalty before the
 * past payments are replayed, so they pay it first. Lendy computes no penalty
 * before the as-of date. Written once at registration and never changed.
 *
 * @property int $id
 * @property int $loan_id
 * @property int $registration_id
 * @property int $period_number
 * @property Carbon $charged_on
 * @property string $amount
 * @property string|null $remarks
 */
class HistoricalPenaltyCharge extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'loan_id',
        'registration_id',
        'period_number',
        'charged_on',
        'amount',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'charged_on' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A historical penalty is never changed; correct the loan through its adjustments.'));
        static::deleting(fn () => throw new LogicException('A historical penalty is never deleted; correct the loan through its adjustments.'));
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }
}
