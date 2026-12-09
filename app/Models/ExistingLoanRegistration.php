<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One Existing Loans Registration wizard (plan §2.2): a draft holding steps 1–6
 * as entered, until Confirm & Save registers the loan. Never a loan itself.
 *
 * @property int $id
 * @property string $status draft|registered|discarded|voided
 * @property int|null $branch_id
 * @property int|null $borrower_id
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property array<string, mixed>|null $payload
 * @property list<array<string, mixed>>|null $original_schedule
 * @property Carbon|null $as_of_date
 * @property array<string, mixed>|null $confirmed_figures
 * @property array<string, string>|null $recorded_figures
 * @property string|null $idempotency_key
 * @property int|null $loan_id
 * @property bool|null $in_opening_balances
 * @property Carbon|null $registered_at
 * @property Carbon|null $discarded_at
 */
class ExistingLoanRegistration extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_REGISTERED = 'registered';

    public const STATUS_DISCARDED = 'discarded';

    /** A registered loan voided while it had no activity in Lendy (plan §3.7). */
    public const STATUS_VOIDED = 'voided';

    /** What voiding a registration may change: its status and who did it. */
    private const VOID_CHANGES = ['status', 'updated_by', 'updated_at'];

    /** The wizard's steps that hold entries, in order (step 7 is the review). */
    public const STEPS = ['member', 'details', 'fees', 'schedule', 'payments', 'reconciliation'];

    /** @var array<string, string> */
    public const STATUS_WORDS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_REGISTERED => 'Registered',
        self::STATUS_DISCARDED => 'Discarded',
        self::STATUS_VOIDED => 'Voided',
    ];

    /**
     * Only a draft changes: Confirm & Save moves it to registered, Discard to
     * discarded, and from then on the row is a record (the loan's history),
     * never edited. One move is allowed after that: a registered row to
     * voided, when its loan is voided (RegisteredLoanVoid), changing nothing
     * but its status and who voided it.
     *
     * Only a draft is ever deleted, by `existing-loans:prune-drafts` once it
     * has gone unused for 90 days. A registered, discarded or voided row stays.
     */
    protected static function booted(): void
    {
        static::updating(function (ExistingLoanRegistration $registration): void {
            $was = $registration->getOriginal('status');

            if ($was === self::STATUS_DRAFT) {
                return;
            }

            $voiding = $was === self::STATUS_REGISTERED
                && $registration->status === self::STATUS_VOIDED
                && array_diff(array_keys($registration->getDirty()), self::VOID_CHANGES) === [];

            if (! $voiding) {
                throw new LogicException("Existing loan registration #{$registration->id} is no longer a draft and never changes; a registered one is only voided.");
            }
        });

        static::deleting(function (ExistingLoanRegistration $registration): void {
            if ($registration->getOriginal('status') !== self::STATUS_DRAFT) {
                throw new LogicException("Existing loan registration #{$registration->id} is never deleted; only an unused draft is pruned.");
            }
        });
    }

    protected $fillable = [
        'status',
        'branch_id',
        'borrower_id',
        'created_by',
        'updated_by',
        'payload',
        'original_schedule',
        'as_of_date',
        'confirmed_figures',
        'recorded_figures',
        'idempotency_key',
        'loan_id',
        'in_opening_balances',
        'registered_at',
        'discarded_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'original_schedule' => 'array',
            'as_of_date' => 'date',
            'confirmed_figures' => 'array',
            'recorded_figures' => 'array',
            'in_opening_balances' => 'boolean',
            'registered_at' => 'datetime',
            'discarded_at' => 'datetime',
        ];
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * One step's saved entries, or null when the step hasn't been saved.
     *
     * @return array<string, mixed>|null
     */
    public function stepPayload(string $step): ?array
    {
        $value = ($this->payload ?? [])[$step] ?? null;

        return is_array($value) ? $value : null;
    }

    public function borrower(): BelongsTo
    {
        return $this->belongsTo(Borrower::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<ExistingLoanAdjustment, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(ExistingLoanAdjustment::class, 'registration_id');
    }
}
