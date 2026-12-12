<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A settings token (contract §2): `vs_` and 43 letters or digits. Only its
 * SHA-256 and its hint ("vs_…abcd") are stored, so it is shown once, when it
 * is issued. It isn't a Sanctum token: only EnsureVendorSettingsToken accepts
 * it, on the settings channel alone.
 *
 * @property int $id
 * @property string $token_hash
 * @property string $hint
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 */
class VendorSettingsToken extends Model
{
    public $timestamps = false;

    public const TOKEN_PATTERN = '/^vs_[A-Za-z0-9]{43}$/';

    protected $fillable = ['token_hash', 'hint', 'created_by', 'created_at', 'last_used_at', 'revoked_at', 'revoked_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_by' => 'integer',
            'revoked_by' => 'integer',
        ];
    }

    /** The stored form of a token: its SHA-256, in hex. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** "vs_…abcd": the prefix and the last four characters. */
    public static function hintOf(string $token): string
    {
        return 'vs_…'.substr($token, -4);
    }

    /**
     * The active token a bearer value opens, or null. A value that isn't a
     * settings token's shape (a `vu_` usage token, a staff token) takes no
     * lookup.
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
