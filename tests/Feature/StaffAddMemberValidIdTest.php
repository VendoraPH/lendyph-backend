<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\Document;
use App\Services\ValidIdService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Traits\AddsMemberValidIds;
use Tests\Traits\SetupLendyPH;

/**
 * ClickUp 14zfbg0fyd8 (Arvin, 2026-12-09) made a valid ID required on Staff Add
 * Member. LLMP-5 (2026-12-12) made it optional; since 2026-12-15 ("Yes, MCC
 * only") that is a per-site switch, off by default, so a valid ID stays required
 * unless the site has IDs optional. An ID that is sent (type, number and
 * picture) is stored with the member in one transaction. Existing members,
 * their edits, Data Import and the hand-off are unchanged.
 */
class StaffAddMemberValidIdTest extends TestCase
{
    use AddsMemberValidIds, SetupLendyPH;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Storage::fake('private');
    }

    /** @return array<string, mixed> */
    private function memberPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Lorna',
            'last_name' => 'Villanueva',
            'birthdate' => '1988-04-02',
            'gender' => 'female',
            'civil_status' => 'single',
            'contact_number' => '09171234567',
            'street_address' => '12 Rizal St.',
            'address' => '12 Rizal St.',
            'city' => 'Butuan',
            'province' => 'Agusan del Norte',
            'branch_id' => $this->branch->id,
        ], $overrides);
    }

    private function memberCount(): int
    {
        return Borrower::query()->where('last_name', 'Villanueva')->count();
    }

    public function test_a_staff_create_without_a_valid_id_is_refused_and_saves_nothing_by_default(): void
    {
        $this->postJson('/api/borrowers', $this->memberPayload())
            ->assertUnprocessable()
            ->assertJsonPath('errors.valid_ids.0', 'Add at least one valid ID: its type, its number and a picture of it.');

        $this->postJson('/api/borrowers', $this->memberPayload(['valid_ids' => []]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.valid_ids.0', 'Add at least one valid ID: its type, its number and a picture of it.');

        $this->assertSame(0, $this->memberCount());
        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_staff_create_without_a_valid_id_is_saved_where_the_site_has_ids_optional(): void
    {
        $this->validIdOptional();

        $response = $this->postJson('/api/borrowers', $this->memberPayload())->assertCreated();
        $this->assertSame(0, Borrower::findOrFail($response->json('data.id'))->documents()->count());

        $this->postJson('/api/borrowers', $this->memberPayload(['first_name' => 'Marites', 'birthdate' => '1990-01-15', 'valid_ids' => []]))
            ->assertCreated();

        $this->assertSame(2, $this->memberCount());
        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_an_id_row_with_a_type_but_no_number_or_no_picture_is_still_refused_in_words(): void
    {
        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [['type' => 'passport', 'front_file' => UploadedFile::fake()->image('front.jpg')]],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors) => $errors['valid_ids.0.id_number'] === ['Enter the ID number.']);

        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [['type' => 'passport', 'id_number' => 'P1234567A']],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors) => $errors['valid_ids.0.front_file'] === ['Choose a picture of the ID\'s front.']);

        $this->assertSame(0, $this->memberCount());
        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_each_part_of_the_id_is_required_in_words(): void
    {
        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [['type' => '', 'id_number' => '']],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', fn (array $errors) => $errors['valid_ids.0.type'] === ['Choose the ID type.']
                && $errors['valid_ids.0.id_number'] === ['Enter the ID number.']
                && $errors['valid_ids.0.front_file'] === ['Choose a picture of the ID\'s front.']);

        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [[
                'type' => 'others',
                'id_number' => 'X-1',
                'front_file' => UploadedFile::fake()->image('front.jpg'),
            ]],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_ids.0.custom_type_name' => 'Enter the ID type\'s name.']);

        $this->assertSame(0, $this->memberCount());
    }

    public function test_the_file_is_checked_by_content_and_by_name(): void
    {
        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [[
                'type' => 'passport',
                'id_number' => 'P1',
                'front_file' => UploadedFile::fake()->createWithContent('id.bat', '%PDF-1.4 test'),
            ]],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_ids.0.front_file']);

        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [[
                'type' => 'passport',
                'id_number' => 'P1',
                'front_file' => UploadedFile::fake()->create('id.jpg', 10, 'application/vnd.ms-excel'),
            ]],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_ids.0.front_file']);

        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [[
                'type' => 'passport',
                'id_number' => 'P1',
                'front_file' => UploadedFile::fake()->image('front.jpg')->size(10241),
            ]],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_ids.0.front_file' => 'The ID\'s front can be at most 10 MB.']);

        $this->assertSame(0, $this->memberCount());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_at_most_five_ids_ride_along(): void
    {
        $ids = [];
        for ($i = 1; $i <= ValidIdService::NEW_MEMBER_MAX_IDS + 1; $i++) {
            $ids[] = ['type' => 'passport', 'id_number' => "P{$i}", 'front_file' => UploadedFile::fake()->image("f{$i}.jpg")];
        }

        $this->postJson('/api/borrowers', $this->memberPayload(['valid_ids' => $ids]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_ids']);

        $this->assertSame(0, $this->memberCount());
    }

    public function test_the_id_pictures_together_stay_under_20_mb_and_nothing_is_stored(): void
    {
        $ids = [
            ['type' => 'passport', 'id_number' => 'P1', 'front_file' => UploadedFile::fake()->image('a.jpg')->size(7000), 'back_file' => UploadedFile::fake()->image('b.jpg')->size(7000)],
            ['type' => 'sss', 'id_number' => 'S1', 'front_file' => UploadedFile::fake()->image('c.jpg')->size(7000)],
        ];

        $this->postJson('/api/borrowers', $this->memberPayload(['valid_ids' => $ids]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.valid_ids.0', ValidIdService::NEW_MEMBER_TOO_LARGE);

        $this->assertSame(0, $this->memberCount());
        $this->assertSame([], Storage::disk('private')->allFiles());

        // Each file keeps its own 10 MB limit, and up to 20 MB together saves.
        $ids[1]['front_file'] = UploadedFile::fake()->image('c.jpg')->size(6000);
        $this->postJson('/api/borrowers', $this->memberPayload(['valid_ids' => $ids]))->assertCreated();
    }

    public function test_an_upload_php_refused_is_refused_in_words_never_a_500(): void
    {
        // Over upload_max_filesize: PHP keeps no file, so there is nothing to measure.
        $refused = new UploadedFile('/nonexistent/upload', 'id.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);

        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [
                ['type' => 'passport', 'id_number' => 'P1', 'front_file' => UploadedFile::fake()->image('a.jpg'), 'back_file' => $refused],
            ],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['valid_ids.0.back_file' => ['The ID\'s back didn\'t upload. Try again with a file of at most 10 MB.']]);

        $this->assertSame(0, $this->memberCount());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_one_id_listed_twice_is_refused_on_the_repeated_rows_number(): void
    {
        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [
                ['type' => 'passport', 'id_number' => 'P-123 4a', 'front_file' => UploadedFile::fake()->image('a.jpg')],
                ['type' => 'sss', 'id_number' => 'P1234A', 'front_file' => UploadedFile::fake()->image('b.jpg')],
                ['type' => 'Passport', 'id_number' => 'p1234a', 'front_file' => UploadedFile::fake()->image('c.jpg')],
            ],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['valid_ids.2.id_number' => [ValidIdService::NEW_MEMBER_REPEATED]]);

        $this->assertSame(0, $this->memberCount());
        $this->assertSame([], Storage::disk('private')->allFiles());

        // The same number on another type is another ID.
        $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [
                ['type' => 'passport', 'id_number' => 'P1234A', 'front_file' => UploadedFile::fake()->image('a.jpg')],
                ['type' => 'sss', 'id_number' => 'P1234A', 'front_file' => UploadedFile::fake()->image('b.jpg')],
            ],
        ]))->assertCreated();
    }

    public function test_a_staff_create_stores_the_member_and_its_ids_with_audit_rows(): void
    {
        $response = $this->postJson('/api/borrowers', $this->memberPayload([
            'valid_ids' => [
                [
                    'type' => 'passport',
                    'id_number' => 'P7654321B',
                    'front_file' => UploadedFile::fake()->image('lorna-passport-front.jpg'),
                    'back_file' => UploadedFile::fake()->image('lorna-passport-back.png'),
                ],
                [
                    'type' => 'others',
                    'custom_type_name' => 'Barangay ID',
                    'id_number' => 'BRGY-22',
                    'front_file' => UploadedFile::fake()->createWithContent('brgy.pdf', "%PDF-1.4\n%%EOF"),
                ],
            ],
        ]))->assertCreated();

        $member = Borrower::findOrFail($response->json('data.id'));
        $documents = $member->documents()->where('type', 'valid_id')->orderBy('id')->get();

        $this->assertSame(
            [['passport', 'P7654321B', 'front', null], ['passport', 'P7654321B', 'back', null], ['others', 'BRGY-22', 'front', 'Barangay ID']],
            $documents->map(fn (Document $d) => [$d->label, $d->id_number, $d->side, $d->custom_type_name])->all(),
        );
        foreach ($documents as $document) {
            Storage::disk('private')->assertExists($document->file_path);
            $this->assertStringStartsWith(ValidIdService::directoryFor($member).'/', $document->file_path);
        }
        $this->assertCount(3, Storage::disk('private')->allFiles());

        $this->getJson("/api/borrowers/{$member->id}/valid-ids")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $uploads = AuditLog::query()
            ->where('action', 'uploaded')
            ->where('auditable_type', Borrower::class)
            ->where('auditable_id', $member->id)
            ->orderBy('id')
            ->pluck('description')
            ->all();
        $this->assertSame([
            "Valid ID (Passport) uploaded for Member #{$member->id}",
            "Valid ID (Barangay ID) uploaded for Member #{$member->id}",
        ], $uploads);
        foreach ($uploads as $description) {
            $this->assertStringNotContainsString('lorna', $description);
            $this->assertStringNotContainsString('.jpg', $description);
        }

        $this->assertDatabaseHas('share_capital_pledges', ['borrower_id' => $member->id]);
    }

    public function test_create_anyway_still_needs_an_id_by_default_and_stores_it(): void
    {
        Borrower::factory()->create(['branch_id' => $this->branch->id, 'first_name' => 'Lorna', 'last_name' => 'Villanueva', 'birthdate' => '1988-04-02']);

        $this->postJson('/api/borrowers', $this->memberPayload(['force' => true]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['valid_ids']);

        $response = $this->postJson('/api/borrowers', $this->withValidId($this->memberPayload(['force' => true])))
            ->assertCreated();

        $this->assertSame(1, Borrower::findOrFail($response->json('data.id'))->documents()->where('type', 'valid_id')->count());
    }

    public function test_create_anyway_saves_without_an_id_where_the_site_has_ids_optional(): void
    {
        $this->validIdOptional();
        Borrower::factory()->create(['branch_id' => $this->branch->id, 'first_name' => 'Lorna', 'last_name' => 'Villanueva', 'birthdate' => '1988-04-02']);

        $this->postJson('/api/borrowers', $this->memberPayload(['force' => true]))->assertCreated();

        $response = $this->postJson('/api/borrowers', $this->withValidId($this->memberPayload(['force' => true])))
            ->assertCreated();

        $this->assertSame(1, Borrower::findOrFail($response->json('data.id'))->documents()->where('type', 'valid_id')->count());
    }

    public function test_a_public_registration_is_unchanged_and_ignores_valid_ids(): void
    {
        $this->app['auth']->forgetGuards();
        $this->assertNull(auth()->user());

        $response = $this->postJson('/api/borrowers', $this->memberPayload([
            'status' => 'pending',
            'valid_ids' => [['type' => 'passport', 'id_number' => 'P1', 'front_file' => UploadedFile::fake()->image('a.jpg')]],
        ]))->assertCreated();

        $member = Borrower::findOrFail($response->json('data.id'));
        $this->assertSame('pending', $member->status);
        $this->assertSame(0, $member->documents()->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_public_registration_without_an_id_is_saved_as_before(): void
    {
        $this->app['auth']->forgetGuards();

        $response = $this->postJson('/api/borrowers', $this->memberPayload(['status' => 'pending']))->assertCreated();

        $this->assertSame('pending', Borrower::findOrFail($response->json('data.id'))->status);
    }

    public function test_the_forms_read_whether_the_site_has_ids_optional(): void
    {
        $this->getJson('/api/modules')->assertOk()->assertJsonPath('features.member_valid_id_optional', false);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/registration/settings')->assertOk()->assertExactJson(['data' => ['valid_id_optional' => false]]);

        $this->validIdOptional();

        $this->getJson('/api/registration/settings')->assertOk()->assertExactJson(['data' => ['valid_id_optional' => true]]);
    }

    public function test_an_edit_never_needs_an_id(): void
    {
        $member = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $this->assertSame(0, $member->documents()->count());

        $this->putJson("/api/borrowers/{$member->id}", ['first_name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Renamed');
    }

    public function test_ids_can_still_be_added_after_the_create(): void
    {
        $response = $this->postJson('/api/borrowers', $this->withValidId($this->memberPayload()))->assertCreated();
        $id = $response->json('data.id');

        $this->postJson("/api/borrowers/{$id}/valid-ids", [
            'type' => 'sss',
            'id_number' => '33-1234567-8',
            'front_file' => UploadedFile::fake()->image('sss.jpg'),
        ])->assertCreated();

        $this->getJson("/api/borrowers/{$id}/valid-ids")->assertOk()->assertJsonCount(2, 'data');
    }
}
