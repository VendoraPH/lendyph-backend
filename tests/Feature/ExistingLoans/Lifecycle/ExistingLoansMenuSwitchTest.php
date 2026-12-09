<?php

namespace Tests\Feature\ExistingLoans\Lifecycle;

use App\Models\MenuVisibilitySwitch;
use App\Services\MenuVisibility\MenuModules;
use App\Services\MenuVisibility\MenuVisibility;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * The wizard's own Menu Visibility switch (plan §2.8): "Existing Loans" under
 * Loans, on by default. Hidden, the wizard's API answers 404; the Add Existing
 * Loan quick entry stays with Data Import's switch, and hiding Data Import no
 * longer hides the wizard.
 */
class ExistingLoansMenuSwitchTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_the_switch_sits_under_loans_on_by_default_and_owns_the_wizard_pages(): void
    {
        $this->assertTrue(MenuModules::has('loans.existing_loans'));
        $this->assertSame('Existing Loans', MenuModules::label('loans.existing_loans'));
        $this->assertSame('loans', MenuModules::parentOf('loans.existing_loans'));
        $this->assertNotContains('loans.existing_loans', app(MenuVisibility::class)->hidden());

        $this->assertSame('loans.existing_loans', MenuModules::forPage('/loans/existing'));
        $this->assertSame('loans.existing_loans', MenuModules::forPage('/loans/existing/12'));
        $this->assertSame('data_import', MenuModules::forPage('/loans/existing/new'));
    }

    public function test_hiding_it_answers_404_on_the_wizard_and_leaves_the_quick_entry_open(): void
    {
        $this->getJson('/api/existing-loans/registrations')->assertOk();

        app(MenuVisibility::class)->save(['loans.existing_loans'], $this->admin);

        $this->getJson('/api/existing-loans/registrations')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->postJson('/api/existing-loans/registrations')->assertNotFound();
        $this->getJson('/api/existing-loans/registrations/999999')->assertNotFound();
        $this->previewEntry()->assertOk();

        app(MenuVisibility::class)->save([], $this->admin);
        $this->getJson('/api/existing-loans/registrations')->assertOk();
        $this->assertTrue(MenuVisibilitySwitch::query()->where('module_key', 'loans.existing_loans')->exists(), 'Switched back on, never removed.');
    }

    public function test_hiding_loans_hides_it_with_its_submenus(): void
    {
        app(MenuVisibility::class)->save(['loans'], $this->admin);

        $this->assertContains('loans.existing_loans', app(MenuVisibility::class)->hidden());
        $this->getJson('/api/existing-loans/registrations')->assertNotFound();
    }

    public function test_hiding_data_import_hides_the_quick_entry_and_no_longer_the_wizard(): void
    {
        app(MenuVisibility::class)->save(['data_import'], $this->admin);

        $this->previewEntry()->assertNotFound();
        $this->saveEntry()->assertNotFound();
        $this->getJson('/api/existing-loans/registrations')->assertOk();
        $this->postJson('/api/existing-loans/registrations')->assertCreated();
    }

    public function test_an_exact_entry_matches_only_its_own_path(): void
    {
        $this->assertTrue(MenuModules::entryMatches('POST existing-loans$', 'POST', ['existing-loans']));
        $this->assertFalse(MenuModules::entryMatches('POST existing-loans$', 'POST', ['existing-loans', 'registrations']));
        $this->assertFalse(MenuModules::entryMatches('POST existing-loans$', 'GET', ['existing-loans']));
        $this->assertContains('existing-loans', MenuModules::blockedFirstSegments());
        $this->assertNotContains('existing-loans$', MenuModules::blockedFirstSegments());
    }
}
