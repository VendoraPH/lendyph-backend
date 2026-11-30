<?php

namespace Tests\Feature\Portal\Admin;

use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\Branch;
use App\Models\PortalTermsVersion;
use App\Models\PortalUser;
use App\Models\User;
use App\Services\Cda\MembershipStatus;
use App\Services\MenuVisibility\MenuVisibility;
use App\Services\Portal\EcommConsent;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Portal\PortalTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The consent to electronic notices belongs to the member, portal or not
 * (2026-11-30). Staff record it on the member page, given or withdrawn, for a
 * member who tells them at the branch: borrowers:update and the member's
 * branch, audited on the member with the staff member and the channel. The
 * portal shows the member the same value.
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

    private function url(Borrower $member): string
    {
        return "/api/borrowers/{$member->id}/ecomm-consent";
    }

    private function staff(array $permissions = ['borrowers:view', 'borrowers:update'], ?Branch $branch = null): User
    {
        $user = User::factory()->inBranches($branch ?? $this->memberBranch)->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function member(array $attributes = []): Borrower
    {
        return Borrower::factory()->create(['branch_id' => $this->memberBranch->id, 'status' => 'active', ...$attributes]);
    }

    /** @return array{consent: true, version: string, read_with_member: true} */
    private function give(): array
    {
        return ['consent' => true, 'version' => (string) PortalTermsVersion::current()?->version, 'read_with_member' => true];
    }

    /** @return Collection<int, AuditLog> */
    private function consentRows(Borrower $member)
    {
        return AuditLog::query()->where('auditable_type', Borrower::class)->where('auditable_id', $member->id)
            ->whereIn('action', ['ecomm_consent_given', 'ecomm_consent_withdrawn'])->orderBy('id')->get();
    }

    public function test_staff_record_a_consent_for_a_member_without_a_portal_account(): void
    {
        $member = $this->member();
        $staff = $this->staff();

        $this->actingAs($staff)->getJson($this->url($member))->assertOk()
            ->assertJsonPath('data.has_portal_account', false)
            ->assertJsonPath('data.ecomm_consent', false)
            ->assertJsonPath('data.can_give', true)
            ->assertJsonPath('data.consent.version', PortalTermsVersion::current()->version);

        $this->actingAs($staff)->putJson($this->url($member), $this->give())->assertOk()->assertJsonPath('data.ecomm_consent', true);
        $this->assertTrue($member->fresh()->acceptsElectronicNotices());

        $this->actingAs($staff)->putJson($this->url($member), ['consent' => false])->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertNull($member->fresh()->ecomm_consent_at);

        $rows = $this->consentRows($member);
        $this->assertSame(['ecomm_consent_given', 'ecomm_consent_withdrawn'], $rows->pluck('action')->all());
        foreach ($rows as $row) {
            $this->assertSame($staff->id, $row->user_id, 'The staff member who recorded it.');
            $this->assertNull($row->portal_user_id);
            $this->assertSame('branch', $row->new_values['channel']);
            $this->assertStringEndsWith('at the branch', (string) $row->description);
            $this->assertNotNull($row->created_at, 'When.');
        }
        $this->assertSame(PortalTermsVersion::current()->version, $rows[0]->new_values['terms_version']);
        $this->assertTrue($rows[0]->new_values['read_with_member']);
    }

    public function test_a_portal_member_sees_and_is_told_what_staff_recorded(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $token = $this->portalToken($portalUser);

        app(EcommConsent::class)->change($portalUser->borrower, true, PortalTermsVersion::current()->version, EcommConsent::CHANNEL_BRANCH, $this->staff());
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.account.ecomm_consent', true);

        app(EcommConsent::class)->change($portalUser->borrower, false, null, EcommConsent::CHANNEL_BRANCH, $this->staff());
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.account.ecomm_consent', false);

        $titles = DatabaseNotification::query()->where('notifiable_type', PortalUser::class)->where('notifiable_id', $portalUser->id)->pluck('data')->map(fn ($data) => $data['title'] ?? null)->all();
        $this->assertContains('Electronic notices: consent recorded', $titles);
        $this->assertContains('Electronic notices: consent withdrawn', $titles);
    }

    public function test_the_portal_account_s_state_doesn_t_matter(): void
    {
        $staff = $this->staff();

        foreach ([PortalUser::STATUS_INVITED, PortalUser::STATUS_LOCKED, PortalUser::STATUS_DISABLED] as $status) {
            $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id], ['status' => $status]);
            $this->actingAs($staff)->putJson($this->url($portalUser->borrower), $this->give())->assertOk()->assertJsonPath('data.ecomm_consent', true);
        }
    }

    public function test_recording_the_choice_already_recorded_writes_nothing(): void
    {
        $member = $this->member();
        $staff = $this->staff();
        $logs = AuditLog::count();

        $this->actingAs($staff)->putJson($this->url($member), ['consent' => false])->assertOk();

        $this->assertSame($logs, AuditLog::count());
    }

    public function test_it_needs_the_permission_and_the_members_branch(): void
    {
        $member = $this->member();

        $this->actingAs($this->staff(['borrowers:view'], Branch::factory()->create()))->getJson($this->url($member))->assertNotFound();
        $this->actingAs($this->staff(['borrowers:view', 'borrowers:update'], Branch::factory()->create()))->putJson($this->url($member), $this->give())->assertNotFound();
        $this->actingAs($this->staff(['borrowers:view']))->putJson($this->url($member), $this->give())->assertForbidden();
        $this->actingAs($this->staff(['borrowers:update']))->getJson($this->url($member))->assertForbidden();

        $this->assertNull($member->fresh()->ecomm_consent_at);
    }

    public function test_a_consent_needs_the_current_text_the_attestation_and_an_active_member(): void
    {
        $staff = $this->staff();
        $member = $this->member();

        $this->actingAs($staff)->putJson($this->url($member), ['consent' => true, 'read_with_member' => true])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->actingAs($staff)->putJson($this->url($member), [...$this->give(), 'version' => 'old'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->actingAs($staff)->putJson($this->url($member), [...$this->give(), 'read_with_member' => false])->assertUnprocessable()->assertJsonValidationErrors('read_with_member');

        $former = $this->member(['status' => 'withdrawn']);
        $this->actingAs($staff)->putJson($this->url($former), $this->give())->assertUnprocessable()->assertJsonPath('errors.consent.0', 'A former member can\'t give consent.');

        foreach (['inactive', 'blacklisted'] as $status) {
            $notActive = $this->member(['status' => $status, 'ecomm_consent_at' => now()]);
            $this->actingAs($staff)->getJson($this->url($notActive))->assertOk()->assertJsonPath('data.can_give', false);
            $this->actingAs($staff)->putJson($this->url($notActive), $this->give())->assertUnprocessable()->assertJsonValidationErrors('consent');
            // Withdrawing never needs any of it.
            $this->actingAs($staff)->putJson($this->url($notActive), ['consent' => false])->assertOk()->assertJsonPath('data.ecomm_consent', false);
        }

        $this->travel(1)->minutes();
        $this->publishTerms(['version' => '2026-12', 'consent_body' => null, 'published_at' => now()]);
        $this->actingAs($staff)->getJson($this->url($member))->assertOk()->assertJsonPath('data.consent', null)->assertJsonPath('data.can_give', false);
        $this->actingAs($staff)->putJson($this->url($member), ['consent' => true, 'version' => '2026-12', 'read_with_member' => true])->assertUnprocessable()->assertJsonValidationErrors('consent');
    }

    public function test_a_former_member_is_opted_out(): void
    {
        $member = $this->member(['ecomm_consent_at' => now()]);
        $this->assertTrue($member->acceptsElectronicNotices());

        $member->forceFill(['status' => 'deceased'])->save();
        $this->assertFalse($member->fresh()->acceptsElectronicNotices());
        $this->actingAs($this->staff())->getJson($this->url($member))->assertOk()->assertJsonPath('data.ecomm_consent', false);

        // A withdrawal still clears what is stored.
        $this->actingAs($this->staff())->putJson($this->url($member), ['consent' => false])->assertOk();
        $this->assertNull($member->fresh()->ecomm_consent_at);
    }

    public function test_the_consent_ends_with_the_membership_and_reactivating_doesn_t_bring_it_back(): void
    {
        $member = $this->member(['ecomm_consent_at' => now()]);

        app(MembershipStatus::class)->end($member, 'deceased', now()->toDateString(), 'Estate notice');
        $this->assertNull($member->fresh()->ecomm_consent_at);
        $row = $this->consentRows($member)->last();
        $this->assertSame('ecomm_consent_withdrawn', $row->action);
        $this->assertSame('membership_ended', $row->new_values['channel']);
        $this->assertNull($row->user_id, 'A system change.');

        app(MembershipStatus::class)->reactivate($member, 'Recorded in error');
        $this->assertFalse($member->fresh()->acceptsElectronicNotices());
    }

    public function test_the_portal_hint_follows_the_member_portal_s_visibility(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);
        $staff = $this->staff();

        $this->actingAs($staff)->getJson($this->url($portalUser->borrower))->assertOk()->assertJsonPath('data.has_portal_account', true);
        app(MenuVisibility::class)->save(['member_portal'], $this->admin);
        $this->actingAs($staff)->getJson($this->url($portalUser->borrower))->assertOk()->assertJsonPath('data.has_portal_account', false);
    }

    public function test_hiding_the_member_portal_never_stops_staff_recording_a_withdrawal(): void
    {
        app(MenuVisibility::class)->save(['member_portal'], $this->admin);
        $member = $this->member(['ecomm_consent_at' => now()]);

        $this->actingAs($this->staff())->putJson($this->url($member), ['consent' => false])->assertOk()->assertJsonPath('data.ecomm_consent', false);
    }

    public function test_the_member_is_checked_again_under_the_lock(): void
    {
        $member = $this->member();
        $stale = $member->fresh();
        $member->forceFill(['status' => 'inactive'])->save();

        $this->expectException(ValidationException::class);
        app(EcommConsent::class)->change($stale, true, PortalTermsVersion::current()->version, EcommConsent::CHANNEL_BRANCH, $this->staff());
    }

    public function test_the_member_s_own_change_is_audited_on_the_member_with_the_portal_channel(): void
    {
        $portalUser = $this->portalMember(['branch_id' => $this->memberBranch->id]);

        $this->portalJson('POST', '/api/portal/auth/ecomm-consent', $this->give(), $this->portalToken($portalUser))->assertOk();

        $row = $this->consentRows($portalUser->borrower)->last();
        $this->assertSame('ecomm_consent_given', $row->action);
        $this->assertSame('portal', $row->new_values['channel']);
        $this->assertSame($portalUser->id, $row->portal_user_id);
        $this->assertNull($row->user_id);
        $this->assertStringEndsWith('in the Member Portal', (string) $row->description);
    }
}
