<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An applied settings change's Idempotency-Key (contract §2), per settings
 * token: the request's hash and the answer, replayed for the same key and body.
 *
 * @property int $id
 * @property int $token_id
 * @property string $key
 * @property string $request_hash
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_body
 */
class VendorSettingsIdempotencyKey extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['token_id', 'key', 'request_hash', 'response_status', 'response_body'];

    protected function casts(): array
    {
        return [
            'token_id' => 'integer',
            'response_status' => 'integer',
            'response_body' => 'array',
        ];
    }
}
