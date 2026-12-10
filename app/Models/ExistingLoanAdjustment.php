<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A documented reconciliation adjustment (plan §2.5): where the cooperative's
 * record differs from the engine's replay on one component, the registered
 * loan opens at the record's figure. `computed` is the replay's figure before
 * any adjustment, `difference` = `recorded` − `computed`.
 *
 * @property int $id
 * @property int $registration_id
 * @property string $component principal|interest|penalty|insurance
 * @property string $computed
 * @property string $recorded
 * @property string $difference
 * @property string $reason
 * @property int|null $document_id
 * @property int|null $approved_by
 */
class ExistingLoanAdjustment extends Model
{
    public const COMPONENTS = ['principal', 'interest', 'penalty', 'insurance'];

    /** @var array<string, string> */
    public const COMPONENT_WORDS = [
        'principal' => 'Principal Balance',
        'interest' => 'Unpaid Interest',
        'penalty' => 'Unpaid Penalty',
        'insurance' => 'Insurance Premium Owed',
    ];

    /**
     * An adjustment changes or goes only while its registration is a draft;
     * once the loan is registered it is part of the loan's history.
     */
    protected static function booted(): void
    {
        $guard = static function (ExistingLoanAdjustment $adjustment): void {
            $status = ExistingLoanRegistration::query()->whereKey($adjustment->registration_id)->value('status');

            if ($status !== ExistingLoanRegistration::STATUS_DRAFT) {
                throw new LogicException("Adjustment #{$adjustment->id} belongs to a registration that is no longer a draft and never changes.");
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    protected $fillable = [
        'registration_id',
        'component',
        'computed',
        'recorded',
        'difference',
        'reason',
        'document_id',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'computed' => 'decimal:2',
            'recorded' => 'decimal:2',
            'difference' => 'decimal:2',
        ];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(ExistingLoanRegistration::class, 'registration_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
