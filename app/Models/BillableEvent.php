<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One row of the deployment's usage ledger for Vendora's CRM (plan §2.6, §4):
 * billing metadata only. Append-only: an event is never edited or deleted; a
 * void appends a linked reversal (BillableEvents::reverse()).
 *
 * @property int $id
 * @property string $uuid
 * @property string $event_type existing_loan_registration|loan_release
 * @property string $entry charge|reversal
 * @property string $channel wizard|quick_entry|release
 * @property int $loan_id
 * @property string|null $loan_display_number
 * @property int|null $restructured_from_loan_id
 * @property Carbon $occurred_at
 * @property string $billing_period YYYY-MM, Manila
 * @property int $list_amount_centavos
 * @property string $currency
 * @property int|null $reverses_event_id
 */
class BillableEvent extends Model
{
    public const UPDATED_AT = null;

    public const EXISTING_LOAN_REGISTRATION = 'existing_loan_registration';

    public const LOAN_RELEASE = 'loan_release';

    protected $fillable = [
        'uuid',
        'event_type',
        'entry',
        'channel',
        'loan_id',
        'loan_display_number',
        'restructured_from_loan_id',
        'occurred_at',
        'billing_period',
        'list_amount_centavos',
        'currency',
        'reverses_event_id',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'list_amount_centavos' => 'integer',
            'loan_id' => 'integer',
            'reverses_event_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A billable event is never changed: append a reversal instead.'));
        static::deleting(fn () => throw new LogicException('A billable event is never deleted: append a reversal instead.'));
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }
}
