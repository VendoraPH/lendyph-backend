<?php

use App\Models\MenuVisibilitySwitch;
use App\Models\User;
use App\Services\MenuVisibility\MenuModules;
use App\Services\MenuVisibility\MenuVisibility;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

uses(TestCase::class, SetupLendyPH::class);

/*
 * Data Import and Member Registration Link in Menu Visibility (ClickUp
 * 14zfbg0fb7b and 14zfbg0fb7r): both on by default and on every site whose
 * saved choices predate them; switching them hides (never deletes) and is
 * reversible; the public registration form stays open.
 */

beforeEach(function () {
    $this->seedAndLogin();
});

it('serves both keys, each on by default, with their pages', function () {
    expect(MenuModules::has('data_import'))->toBeTrue()
        ->and(MenuModules::has('members.registration_link'))->toBeTrue()
        ->and(MenuModules::forPage('/settings/data-import'))->toBe('data_import')
        ->and(MenuModules::forPage('/printables/data-template'))->toBe('data_import')
        ->and(MenuModules::forPage('/printables'))->toBe('documents', 'The rest of Documents stays with Documents.')
        ->and(MenuModules::blocks('members.registration_link'))->toBe([])
        ->and(app(MenuVisibility::class)->hidden())->not->toContain('data_import')
        ->and(app(MenuVisibility::class)->hidden())->not->toContain('members.registration_link');
});

it('keeps a site\'s earlier choices and shows the new keys on', function () {
    // A site that hid Accounting and Reminders before these keys existed.
    $admin = User::query()->where('username', 'super_admin')->firstOrFail();
    app(MenuVisibility::class)->save(['accounting', 'loans.reminders'], $admin);

    $hidden = app(MenuVisibility::class)->hidden();

    expect($hidden)->toContain('accounting')->toContain('loans.reminders')
        ->and($hidden)->not->toContain('data_import')
        ->and($hidden)->not->toContain('members.registration_link');
});

it('hides Data Import and its import API, and shows them again with nothing deleted', function () {
    $admin = User::query()->where('username', 'super_admin')->firstOrFail();
    $this->actingAs($admin)->getJson('/api/imports')->assertOk();

    app(MenuVisibility::class)->save(['data_import'], $admin);
    $this->actingAs($admin)->getJson('/api/imports')->assertNotFound();
    expect(MenuVisibilitySwitch::query()->where('module_key', 'data_import')->value('hidden'))->toBeTrue();

    app(MenuVisibility::class)->save([], $admin);
    $this->actingAs($admin)->getJson('/api/imports')->assertOk();
    expect(MenuVisibilitySwitch::query()->where('module_key', 'data_import')->exists())->toBeTrue('Switched back on, never removed.');
});

it('hides the registration link with Members, and never closes public registration', function () {
    $admin = User::query()->where('username', 'super_admin')->firstOrFail();

    app(MenuVisibility::class)->save(['members.registration_link'], $admin);
    expect(app(MenuVisibility::class)->hidden())->toBe(['members.registration_link'])
        ->and(MenuModules::blockingModule('POST', 'api/borrowers', app(MenuVisibility::class)->hidden()))->toBeNull();

    app(MenuVisibility::class)->save(['members'], $admin);
    expect(app(MenuVisibility::class)->hidden())->toContain('members')->toContain('members.registration_link');
});
