<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A runtime feature switch (contract §1, feature.*). A key with no row takes
 * its feature's default: on, except member_valid_id_optional,
 * share_capital_import_journals and void_payment_password.
 * Written only by App\Services\Modules\FeatureSwitches.
 *
 * @property int $id
 * @property string $key
 * @property bool $enabled
 * @property int|null $updated_by
 */
class ModuleSwitch extends Model
{
    protected $fillable = ['key', 'enabled', 'updated_by'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'updated_by' => 'integer',
        ];
    }
}
