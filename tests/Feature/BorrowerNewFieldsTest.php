<?php

use App\Models\Borrower;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Traits\AddsMemberValidIds;

uses(TestCase::class, AddsMemberValidIds::class);

beforeEach(function () {
    $this->branch = Branch::first();
    $this->admin = User::where('username', 'super_admin')->first();
    $this->actingAs($this->admin);
    Storage::fake('private');
});

it('rejects duplicate email on create', function () {
    Borrower::factory()->create(['branch_id' => $this->branch->id, 'email' => 'taken@example.com']);

    $this->postJson('/api/borrowers', [
        'first_name' => 'Some',
        'last_name' => 'One',
        'email' => 'taken@example.com',
        'branch_id' => $this->branch->id,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

it('rejects pledge_amount above the max cap', function () {
    $this->postJson('/api/borrowers', [
        'first_name' => 'Big',
        'last_name' => 'Pledger',
        'branch_id' => $this->branch->id,
        'pledge_amount' => 99999999,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['pledge_amount']);
});

it('rejects invalid contact_number format', function () {
    $this->postJson('/api/borrowers', [
        'first_name' => 'Bad',
        'last_name' => 'Number',
        'branch_id' => $this->branch->id,
        'contact_number' => 'not-a-phone',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['contact_number']);
});

it('accepts PH mobile and international contact_number formats', function () {
    $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Valid',
        'last_name' => 'One',
        'branch_id' => $this->branch->id,
        'contact_number' => '09171234567',
        'birthdate' => '1990-05-12',
        'civil_status' => 'single',
        'gender' => 'female',
        'address' => '12 Mabini St',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
    ]))->assertCreated();

    $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Valid',
        'last_name' => 'Two',
        'branch_id' => $this->branch->id,
        'contact_number' => '+639171234568',
        'birthdate' => '1991-06-13',
        'civil_status' => 'single',
        'gender' => 'female',
        'address' => '12 Mabini St',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
    ]))->assertCreated();
});

it('rejects birthdate before 1900', function () {
    $this->postJson('/api/borrowers', [
        'first_name' => 'Ancient',
        'last_name' => 'One',
        'branch_id' => $this->branch->id,
        'birthdate' => '1850-01-01',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['birthdate']);
});

it('rejects applicants under 18 years old', function () {
    $this->postJson('/api/borrowers', [
        'first_name' => 'Too',
        'last_name' => 'Young',
        'branch_id' => $this->branch->id,
        'birthdate' => now()->subYears(15)->toDateString(),
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['birthdate']);
});

it('accepts an adult (18+) birthdate', function () {
    $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Old',
        'last_name' => 'Enough',
        'branch_id' => $this->branch->id,
        'birthdate' => now()->subYears(25)->toDateString(),
        'civil_status' => 'single',
        'gender' => 'female',
        'address' => '12 Mabini St',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
        'contact_number' => '09170000222',
    ]))->assertCreated();
});

it('accepts pledge_amount on borrower create and uses it for the pledge', function () {
    $response = $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Test',
        'last_name' => 'User',
        'branch_id' => $this->branch->id,
        'pledge_amount' => 1500,
        'birthdate' => '1990-05-12',
        'civil_status' => 'single',
        'gender' => 'female',
        'address' => '12 Mabini St',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
        'contact_number' => '09170000222',
    ]))->assertCreated();

    $borrowerId = $response->json('data.id');
    $borrower = Borrower::find($borrowerId);

    expect((float) $borrower->pledge_amount)->toBe(1500.0);
    expect((float) $borrower->shareCapitalPledge->amount)->toBe(1500.0);
});

it('defaults pledge_amount to zero when not provided', function () {
    $response = $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Test',
        'last_name' => 'User',
        'branch_id' => $this->branch->id,
        'birthdate' => '1990-05-12',
        'civil_status' => 'single',
        'gender' => 'female',
        'address' => '12 Mabini St',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
        'contact_number' => '09170000222',
    ]))->assertCreated();

    $borrower = Borrower::find($response->json('data.id'));

    expect((float) $borrower->pledge_amount)->toBe(0.0);
    expect((float) $borrower->shareCapitalPledge->amount)->toBe(0.0);
});

it('accepts structured address fields on borrower create', function () {
    $response = $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Test',
        'last_name' => 'User',
        'branch_id' => $this->branch->id,
        'street_address' => '123 Main St',
        'barangay' => 'Poblacion',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
        'birthdate' => '1990-05-12',
        'civil_status' => 'single',
        'gender' => 'female',
        'contact_number' => '09170000222',
    ]))->assertCreated();

    $borrower = Borrower::find($response->json('data.id'));

    expect($borrower->street_address)->toBe('123 Main St');
    expect($borrower->barangay)->toBe('Poblacion');
    expect($borrower->city)->toBe('Butuan');
    expect($borrower->province)->toBe('Agusan del Norte');
});

it('accepts date_hired on borrower create and exposes it in the resource', function () {
    $response = $this->postJson('/api/borrowers', $this->withValidId([
        'first_name' => 'Employed',
        'last_name' => 'Person',
        'branch_id' => $this->branch->id,
        'employer_or_business' => 'Acme Corp',
        'date_hired' => '2020-03-01',
        'birthdate' => '1990-05-12',
        'civil_status' => 'single',
        'gender' => 'female',
        'address' => '12 Mabini St',
        'city' => 'Butuan',
        'province' => 'Agusan del Norte',
        'contact_number' => '09170000222',
    ]))->assertCreated();

    $borrower = Borrower::find($response->json('data.id'));
    expect($borrower->date_hired->toDateString())->toBe('2020-03-01');

    $this->getJson("/api/borrowers/{$borrower->id}")
        ->assertSuccessful()
        ->assertJsonPath('data.date_hired', '2020-03-01');
});

it('rejects a future date_hired', function () {
    $this->postJson('/api/borrowers', [
        'first_name' => 'Future',
        'last_name' => 'Hire',
        'branch_id' => $this->branch->id,
        'date_hired' => now()->addYear()->toDateString(),
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['date_hired']);
});

it('exposes new fields in BorrowerResource', function () {
    $borrower = Borrower::factory()->create([
        'branch_id' => $this->branch->id,
        'street_address' => '456 Oak Ave',
        'city' => 'Cebu',
        'pledge_amount' => 750,
    ]);

    $response = $this->getJson("/api/borrowers/{$borrower->id}")->assertSuccessful();

    expect($response->json('data.street_address'))->toBe('456 Oak Ave');
    expect($response->json('data.city'))->toBe('Cebu');
    expect((float) $response->json('data.pledge_amount'))->toBe(750.0);
});

it('uploads valid id with front and back files plus id_number', function () {
    $borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);
    $front = UploadedFile::fake()->image('front.jpg');
    $back = UploadedFile::fake()->image('back.jpg');

    $response = $this->postJson("/api/borrowers/{$borrower->id}/valid-ids", [
        'type' => "Driver's License",
        'id_number' => 'N01-23-456789',
        'front_file' => $front,
        'back_file' => $back,
    ])->assertCreated();

    $documents = $response->json('data');
    expect($documents)->toHaveCount(2);

    $this->assertDatabaseHas('documents', [
        'documentable_type' => Borrower::class,
        'documentable_id' => $borrower->id,
        'type' => 'valid_id',
        'label' => "Driver's License",
        'id_number' => 'N01-23-456789',
        'side' => 'front',
    ]);

    $this->assertDatabaseHas('documents', [
        'documentable_id' => $borrower->id,
        'side' => 'back',
    ]);
});

it('uploads valid id with only front_file (no back)', function () {
    $borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);

    $response = $this->postJson("/api/borrowers/{$borrower->id}/valid-ids", [
        'type' => 'PhilSys ID',
        'front_file' => UploadedFile::fake()->image('philsys.jpg'),
        'id_number' => '1234-5678-9012',
    ])->assertCreated();

    expect($response->json('data'))->toHaveCount(1);
});

it('still supports legacy single file upload', function () {
    $borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);

    $response = $this->postJson("/api/borrowers/{$borrower->id}/valid-ids", [
        'type' => 'PhilSys ID',
        'file' => UploadedFile::fake()->image('philsys.jpg'),
        'id_number' => '1234-5678-9012',
    ])->assertCreated();

    // Legacy shape: returns single document object
    expect($response->json('data.type'))->toBe('valid_id');
    expect($response->json('data.label'))->toBe('PhilSys ID');
});
