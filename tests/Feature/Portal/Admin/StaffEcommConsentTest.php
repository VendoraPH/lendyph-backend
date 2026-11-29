<?php

namespace Tests\Feature\Portal\Admin;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\PortalTermsVersion;
use App\Models\PortalUser;
use App\Models\User;
use App\Services\Portal\EcommConsent;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Portal\PortalTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Staff record a member's consent to electronic notices on the member page,
 * given or withdrawn, for a member who tells them at the branch: borrowers:
 * update and the member's branch, audited with the staff member and the
 * channel, shown to the member in the portal.
 */
class StaffEcommConsentTest extends TestCase
{
    use PortalTestHelpers, SetupLendyPH;

    private Branch $memberBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->enablePortal();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->memberBranch = Branch::factory()->create();
    }

    private function url(PortalUser $portalUser): string
    {
        return "/api/borrowers/{$portalUser->borrower_id}/ecomm-consent";
    }

    private function staff(array $permissions = ['borrowers:view', 'borrowers:update'], ?Branch $branch = null): User
    {
        $user = User::factory()->inBranches($branch ?? $this->memberBranch)->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** @return array{consent: true, version: string, read_with_member: true} */
    private function give(): array
    {
        return ['consent' => true, 'version' => (string) PortalTermsVersion::current()?->version, 'read_with_member' => true];
    }

    public function test_staff_record_a_consent_and_its_withdrawal_and_the_portal_shows_it(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $staff = $this->staff();

        $this->actingAs($staff)->getJson($this->url($portalUser))->assertOk()
            ->assertJsonPath('data.has_portal_account', true)
            ->assertJsonPath('data.ecomm_consent', false)
            ->assertJsonPath('data.can_give', true)
            ->assertJsonPath('data.consent.version', PortalTermsVersion::current()->version);

        $this->actingAs($staff)->putJson($this->url($portalUser), $this->give())->assertOk()->assertJsonPath('data.ecomm_consent', true);
        $this->assertTrue($portalUser->fresh()->acceptsElectronicNotices());

        $this->actingAs($staff)->putJson($this->url($portalUser), ['consent' => false])->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertNull($portalUser->fresh()->ecomm_consent_at);

        $rows = AuditLog::query()->where('auditable_type', PortalUser::class)->where('auditable_id', $portalUser->id)
            ->whereIn('action', ['portal_ecomm_consent_given', 'portal_ecomm_consent_withdrawn'])->orderBy('id')->get();
        $this->assertSame(['portal_ecomm_consent_given', 'portal_ecomm_consent_withdrawn'], $rows->pluck('action')->all());
        foreach ($rows as $row) {
            $this->assertSame($staff->id, $row->user_id, 'The staff member who recorded it.');
            $this->assertNull($row->portal_user_id);
            $this->assertSame('branch', $row->new_values['channel']);
            $this->assertStringEndsWith('at the branch', (string) $row->description);
        }
        $this->assertSame(PortalTermsVersion::current()->version, $rows[0]->new_values['terms_version']);
        $this->assertTrue($rows[0]->new_values['read_with_member']);

        // The member is told in the portal, each time.
        $titles = DatabaseNotification::query()->where('notifiable_type', PortalUser::class)->where('notifiable_id', $portalUser->id)->pluck('data')->map(fn ($data) => $data['title'] ?? null)->all();
        $this->assertContains('Electronic notices: consent recorded', $titles);
        $this->assertContains('Electronic notices: consent withdrawn', $titles);
    }

    public function test_the_portal_shows_what_staff_recorded(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $token = $this->portalToken($portalUser);

        app(EcommConsent::class)->change($portalUser, true, PortalTermsVersion::current()->version, EcommConsent::CHANNEL_BRANCH, $this->staff());
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.account.ecomm_consent', true);

        app(EcommConsent::class)->change($portalUser, false, null, EcommConsent::CHANNEL_BRANCH, $this->staff());
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.account.ecomm_consent', false);
    }

    public function test_recording_the_choice_already_recorded_writes_nothing(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $staff = $this->staff();
        $logs = AuditLog::count();

        $this->actingAs($staff)->putJson($this->url($portalUser), ['consent' => false])->assertOk();

        $this->assertSame($logs, AuditLog::count());
    }

    public function test_it_needs_the_permission_and_the_members_branch(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);

        $this->actingAs($this->staff(['borrowers:view'], Branch::factory()->create()))->getJson($this->url($portalUser))->assertNotFound();
        $this->actingAs($this->staff(['borrowers:view', 'borrowers:update'], Branch::factory()->create()))->putJson($this->url($portalUser), $this->give())->assertNotFound();
        $this->actingAs($this->staff(['borrowers:view']))->putJson($this->url($portalUser), $this->give())->assertForbidden();
        $this->actingAs($this->staff(['borrowers:update']))->getJson($this->url($portalUser))->assertForbidden();

        $this->assertNull($portalUser->fresh()->ecomm_consent_at);
    }

    public function test_a_consent_needs_the_current_text_an_account_and_a_current_member(): void
    {
        $staff = $this->staff();
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);

        $this->actingAs($staff)->putJson($this->url($portalUser), ['consent' => true, 'read_with_member' => true])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->actingAs($staff)->putJson($this->url($portalUser), [...$this->give(), 'version' => 'old'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->actingAs($staff)->putJson($this->url($portalUser), [...$this->give(), 'read_with_member' => false])->assertUnprocessable()->assertJsonValidationErrors('read_with_member');

        // Only an active member, whose account is active, so they see it and are told.
        foreach (['inactive', 'blacklisted'] as $memberStatus) {
            $notActive = $this->portalMember(['branch_id' => $this->memberBranch->id, 'status' => $memberStatus]);
            $this->actingAs($staff)->putJson($this->url($notActive), $this->give())
                ->assertUnprocessable()->assertJsonPath('errors.consent.0', 'The member isn\'t active, so they can\'t use the portal to see or change this consent.');
        }

        foreach ([PortalUser::STATUS_INVITED, PortalUser::STATUS_LOCKED] as $status) {
            $inactive = $this->portalMember(['branch_id' => $this->memberBranch->id], ['status' => $status]);
            $this->actingAs($staff)->getJson($this->url($inactive))->assertOk()->assertJsonPath('data.can_give', false);
            $this->actingAs($staff)->putJson($this->url($inactive), $this->give())->assertUnprocessable()->assertJsonValidationErrors('consent');
        }

        $former = $this->portalMember(['branch_id' => $this->memberBranch->id, 'status' => 'withdrawn']);
        $this->actingAs($staff)->putJson($this->url($former), $this->give())->assertUnprocessable()->assertJsonPath('errors.consent.0', 'A former member can\'t give consent.');

        $disabled = $this->portalMember(['branch_id' => $this->memberBranch->id], ['status' => PortalUser::STATUS_DISABLED, 'ecomm_consent_at' => now()]);
        $this->actingAs($staff)->putJson($this->url($disabled), $this->give())->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->actingAs($staff)->putJson($this->url($disabled), ['consent' => false])->assertOk()->assertJsonPath('data.ecomm_consent', false);

        $member = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $member->delete();
        $this->actingAs($staff)->getJson("/api/borrowers/{$member->borrower_id}/ecomm-consent")->assertOk()->assertJsonPath('data.has_portal_account', false)->assertJsonPath('data.can_give', false);
        $this->actingAs($staff)->putJson("/api/borrowers/{$member->borrower_id}/ecomm-consent", $this->give())
            ->assertUnprocessable()->assertJsonPath('errors.consent.0', 'This member has no Member Portal account yet, which is where the consent is kept. Invite them to the portal first.');

        $this->travel(1)->minutes();
        $this->publishTerms(['version' => '2026-12', 'consent_body' => null, 'published_at' => now()]);
        $this->actingAs($staff)->getJson($this->url($portalUser))->assertOk()->assertJsonPath('data.consent', null)->assertJsonPath('data.can_give', false);
        $this->actingAs($staff)->putJson($this->url($portalUser), ['consent' => true, 'version' => '2026-12'])->assertUnprocessable()->assertJsonValidationErrors('consent');
    }

    public function test_a_consent_waits_while_the_member_owes_new_terms_but_a_withdrawal_does_not(): void
    {
        $staff = $this->staff();
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id], ['ecomm_consent_at' => now()]);
        $this->travel(1)->minutes();
        $terms = $this->publishTerms(['version' => '2026-12', 'requires_reacceptance' => true, 'published_at' => now()]);

        $this->actingAs($staff)->putJson($this->url($portalUser), ['consent' => false])->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->actingAs($staff)->putJson($this->url($portalUser), ['consent' => true, 'version' => $terms->version, 'read_with_member' => true])
            ->assertUnprocessable()->assertJsonPath('errors.consent.0', 'The member owes the updated portal terms. Record the consent once they have accepted them.');
    }

    public function test_the_account_is_checked_again_under_the_lock(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $stale = $portalUser->fresh();
        $portalUser->forceFill(['status' => PortalUser::STATUS_DISABLED])->save();

        $this->expectException(ValidationException::class);
        app(EcommConsent::class)->change($stale, true, PortalTermsVersion::current()->version, EcommConsent::CHANNEL_BRANCH, $this->staff());
    }

    public function test_the_member_s_own_change_is_audited_with_the_portal_channel(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);

        $this->portalJson('POST', '/api/portal/auth/ecomm-consent', $this->give(), $this->portalToken($portalUser))->assertOk();

        $row = AuditLog::query()->where('action', 'portal_ecomm_consent_given')->latest('id')->firstOrFail();
        $this->assertSame('portal', $row->new_values['channel']);
        $this->assertSame($portalUser->id, $row->portal_user_id);
        $this->assertNull($row->user_id);
        $this->assertStringEndsWith('in the Member Portal', (string) $row->description);
    }
}
