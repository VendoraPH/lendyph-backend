<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A usage feed token (CRM sales wave S4, S4-L7): `vu_` and 32 random bytes,
 * base64url. Only its SHA-256 is stored, so it is shown once, when it is
 * issued. It isn't a Sanctum token: only EnsureVendorUsageToken accepts it,
 * on the feed alone.
 *
 * @property int $id
 * @property string $token_hash
 * @property string $prefix
 * @property int|null $issued_by
 * @property Carbon $issued_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 */
class VendorUsageToken extends Model
{
    public $timestamps = false;

    /** `vu_` and 32 bytes, base64url without padding. */
    public const TOKEN_PATTERN = '/^vu_[A-Za-z0-9_-]{43}$/';

    protected $fillable = ['token_hash', 'prefix', 'issued_by', 'issued_at', 'last_used_at', 'revoked_at', 'revoked_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'issued_by' => 'integer',
            'revoked_by' => 'integer',
        ];
    }

    /** The stored form of a token: its SHA-256, in hex. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The active token a bearer value opens, or null. A value that isn't a
     * usage token's shape takes no lookup.
     */
    public static function resolve(?string $token): ?self
    {
        if ($token === null || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }

        return static::query()->active()->where('token_hash', self::hashToken($token))->first();
    }

    /** Tokens not revoked. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
