<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Vendora Link → Settings Link (contract §2), one row per
 * deployment, always id 1. Written only by
 * App\Services\VendorSettings\VendorSettingsLinks.
 *
 * @property int $id
 * @property bool $enabled
 * @property list<string>|null $allowed_ips
 * @property int|null $updated_by
 */
class VendorSettingsLink extends Model
{
    public const ROW_ID = 1;

    protected $fillable = ['enabled', 'allowed_ips', 'updated_by'];

    protected $attributes = ['enabled' => false];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'allowed_ips' => 'array',
            'updated_by' => 'integer',
        ];
    }

    /** The deployment's row, made switched off the first time it is needed. */
    public static function current(): self
    {
        $row = static::query()->find(self::ROW_ID);

        if ($row !== null) {
            return $row;
        }

        DB::table('vendor_settings_links')->insertOrIgnore([
            'id' => self::ROW_ID,
            'enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return static::query()->findOrFail(self::ROW_ID);
    }

    /** The row when it exists, without making it. */
    public static function peek(): ?self
    {
        return static::query()->find(self::ROW_ID);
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
