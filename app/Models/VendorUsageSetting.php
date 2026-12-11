<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Vendora Billing Link (CRM sales wave S4), one row per deployment,
 * always id 1 (current()). Written only by
 * App\Services\VendorUsage\VendorUsageSettings.
 *
 * The HMAC secret and the Ed25519 secret key are kept with the `encrypted`
 * cast and hidden from every array or JSON form of the model.
 *
 * @property int $id
 * @property bool $enabled
 * @property bool $amounts_shared
 * @property list<string>|null $allowed_ips
 * @property string|null $hmac_secret
 * @property string|null $signing_secret_key base64 of the 64-byte Ed25519 secret key
 * @property string|null $signing_public_key base64 of the 32-byte Ed25519 public key
 * @property Carbon|null $first_enabled_at
 * @property int|null $updated_by
 */
class VendorUsageSetting extends Model
{
    public const ROW_ID = 1;

    protected $fillable = ['enabled', 'amounts_shared', 'allowed_ips', 'updated_by'];

    protected $hidden = ['hmac_secret', 'signing_secret_key'];

    protected $attributes = [
        'enabled' => false,
        'amounts_shared' => false,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'amounts_shared' => 'boolean',
            'allowed_ips' => 'array',
            'hmac_secret' => 'encrypted',
            'signing_secret_key' => 'encrypted',
            'first_enabled_at' => 'datetime',
            'updated_by' => 'integer',
        ];
    }

    /**
     * The deployment's row, made with everything off the first time it is
     * read. Two first reads at once insert it once (a fixed id).
     */
    public static function current(): self
    {
        $row = static::query()->find(self::ROW_ID);

        if ($row !== null) {
            return $row;
        }

        DB::table('vendor_usage_settings')->insertOrIgnore([
            'id' => self::ROW_ID,
            'enabled' => false,
            'amounts_shared' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return static::query()->findOrFail(self::ROW_ID);
    }

    /** The row when it exists, without making it (the feed reads this). */
    public static function peek(): ?self
    {
        return static::query()->find(self::ROW_ID);
    }

    /** Whether the HMAC secret and both halves of the signing key pair exist. */
    public function hasKeys(): bool
    {
        return is_string($this->hmac_secret) && $this->hmac_secret !== ''
            && is_string($this->signing_secret_key) && $this->signing_secret_key !== ''
            && is_string($this->signing_public_key) && $this->signing_public_key !== '';
    }

    /** @return list<string> */
    public function allowedIps(): array
    {
        return array_values(array_filter((array) ($this->allowed_ips ?? []), 'is_string'));
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
