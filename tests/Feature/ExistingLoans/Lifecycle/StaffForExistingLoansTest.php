<?php

namespace Tests\Feature\ExistingLoans\Lifecycle;

use App\Models\Borrower;
use App\Models\Branch;
use App\Models\User;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * The wizard's account-officer picker: `GET /staff?for=existing_loans
 * &borrower_id=` answers an `existing_loans:create` holder with the names
 * of the active staff who hold `loans:create` and work in the member's
 * branch (or see every branch). Names only, as every staff list.
 */
class StaffForExistingLoansTest extends TestCase
{
    use BuildsRegistrations;

    private Branch $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->otherBranch = Branch::factory()->create();
    }

    public function test_it_lists_loans_create_holders_in_the_members_branch_by_name_only(): void
    {
        $officer = $this->named($this->staffWith(['loans:create'], [$this->branch->id]), 'Rosa', 'Reyes');
        $viewer = $this->named($this->staffWith(['loans:view'], [$this->branch->id]), 'Vic', 'Viewer');
        $elsewhere = $this->named($this->staffWith(['loans:create'], [$this->otherBranch->id]), 'Far', 'Away');
        $headOffice = $this->named($this->staffWith(['loans:create', 'branches:view_all'], [$this->otherBranch->id]), 'Hana', 'Head');
        $inactive = $this->named($this->staffWith(['loans:create'], [$this->branch->id]), 'Gone', 'Staff');
        $inactive->update(['status' => 'inactive']);

        $response = $this->getJson("/api/staff?for=existing_loans&borrower_id={$this->member->id}&per_page=100")->assertOk();

        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($officer->id, $ids);
        $this->assertContains($headOffice->id, $ids);
        $this->assertContains($this->admin->id, $ids);
        $this->assertNotContains($viewer->id, $ids);
        $this->assertNotContains($elsewhere->id, $ids);
        $this->assertNotContains($inactive->id, $ids);
        foreach ($response->json('data') as $row) {
            $this->assertSame(['id', 'full_name'], array_keys($row));
        }

        $this->assertSame(['Rosa Reyes'], array_column(
            $this->getJson("/api/staff?for=existing_loans&borrower_id={$this->member->id}&search=Rosa")->assertOk()->json('data'),
            'full_name',
        ));
    }

    public function test_it_needs_existing_loans_create_and_a_member_in_the_callers_branches(): void
    {
        $this->actingAs($this->staffWith(['loans:create', 'existing_loans:view'], [$this->branch->id]))
            ->getJson("/api/staff?for=existing_loans&borrower_id={$this->member->id}")
            ->assertForbidden();

        $clerk = $this->staffWith(['existing_loans:view', 'existing_loans:create'], [$this->branch->id]);
        $this->actingAs($clerk)->getJson("/api/staff?for=existing_loans&borrower_id={$this->member->id}")->assertOk();

        $this->actingAs($clerk)->getJson('/api/staff?for=existing_loans')
            ->assertUnprocessable()
            ->assertJsonPath('errors.borrower_id.0', 'Choose the member first: the account officer is picked from the member\'s branch.');

        $stranger = Borrower::factory()->create(['branch_id' => $this->otherBranch->id]);
        $this->actingAs($clerk)->getJson("/api/staff?for=existing_loans&borrower_id={$stranger->id}")
            ->assertUnprocessable()
            ->assertJsonPath('errors.borrower_id.0', 'Choose one of the members in your branches.');

        // A branch clerk sees exactly whom step 2 accepts: head office staff
        // who can create loans are listed though they share no branch.
        $headOffice = $this->staffWith(['loans:create', 'branches:view_all'], [$this->otherBranch->id]);
        $this->assertContains($headOffice->id, array_column(
            $this->actingAs($clerk)->getJson("/api/staff?for=existing_loans&borrower_id={$this->member->id}&per_page=100")->assertOk()->json('data'),
            'id',
        ));

        // A clerk holding only the wizard's permission doesn't open the loan list.
        $this->actingAs($clerk)->getJson('/api/staff')->assertForbidden();
    }

    private function named(User $user, string $first, string $last): User
    {
        $user->update(['first_name' => $first, 'last_name' => $last]);

        return $user;
    }
}
