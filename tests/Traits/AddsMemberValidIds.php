<?php

namespace Tests\Traits;

use App\Models\ModuleSwitch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Staff Add Member (POST /borrowers, signed in) needs at least one valid ID
 * with its type, number and picture (ClickUp 14zfbg0fyd8), unless the site has
 * IDs optional (LLMP-5, MCC only). Tests that create a member as staff add one
 * with withValidId().
 */
trait AddsMemberValidIds
{
    /**
     * The payload with one complete valid ID added. The `private` disk is
     * faked first unless the test already faked it, so no file reaches the
     * real storage folder and nothing the test stored is wiped.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function withValidId(array $payload, string $type = 'passport', string $idNumber = 'P1234567A'): array
    {
        if (! str_contains(str_replace('\\', '/', Storage::disk('private')->path('')), 'framework/testing/disks/private')) {
            Storage::fake('private');
        }

        return $payload + [
            'valid_ids' => [[
                'type' => $type,
                'id_number' => $idNumber,
                'front_file' => UploadedFile::fake()->image('front.jpg'),
            ]],
        ];
    }

    /**
     * The site lets a member be registered with no valid ID, as Vendora CRM
     * switches it on (feature.member_valid_id_optional). Off by default.
     */
    protected function validIdOptional(): void
    {
        ModuleSwitch::query()->updateOrCreate(['key' => 'member_valid_id_optional'], ['enabled' => true]);
    }
}
