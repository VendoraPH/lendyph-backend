<?php

namespace Tests\Feature\Portal\Auth;

use App\Models\AuditLog;
use App\Models\PortalUser;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Feature\Portal\PortalTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The optional consent to electronic notices (owner pack, 2026-11-29): a
 * member gives or withdraws it from the portal's profile, each change is
 * audited, and a member starts opted out.
 */
class PortalEcommConsentTest extends TestCase
{
    use PortalTestHelpers, SetupLendyPH;

    private const URL = '/api/portal/auth/ecomm-consent';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->enablePortal();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_a_member_starts_opted_out_and_can_give_withdraw_and_give_again(): void
    {
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);

        $this->assertFalse($portalUser->acceptsElectronicNotices());
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()
            ->assertJsonPath('data.account.ecomm_consent', false)
            ->assertJsonPath('data.terms.has_consent', true);

        $this->portalJson('POST', self::URL, ['consent' => true], $token)->assertOk()->assertJsonPath('data.ecomm_consent', true);
        $this->assertTrue($portalUser->fresh()->acceptsElectronicNotices());

        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertNull($portalUser->fresh()->ecomm_consent_at);
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.account.ecomm_consent', false);

        $this->travel(1)->minutes();
        $this->portalJson('POST', self::URL, ['consent' => true], $token)->assertOk()->assertJsonPath('data.ecomm_consent', true);
        $this->assertTrue($portalUser->fresh()->acceptsElectronicNotices());

        $rows = AuditLog::query()->where('portal_user_id', $portalUser->id)->whereIn('action', ['portal_ecomm_consent_given', 'portal_ecomm_consent_withdrawn'])->orderBy('id')->get();
        $this->assertSame(['portal_ecomm_consent_given', 'portal_ecomm_consent_withdrawn', 'portal_ecomm_consent_given'], $rows->pluck('action')->all());
        $this->assertSame(['ecomm_consent' => false], $rows[0]->old_values);
        $this->assertSame(true, $rows[0]->new_values['ecomm_consent']);
        $this->assertNotEmpty($rows[0]->new_values['terms_version']);
        $this->assertSame(['ecomm_consent' => false], $rows[1]->new_values);
        foreach ($rows as $row) {
            $this->assertSame('member', $row->actor_type);
            $this->assertNull($row->user_id);
            $this->assertSame(PortalUser::class, $row->auditable_type);
        }
    }

    public function test_sending_the_current_choice_writes_nothing(): void
    {
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);
        $logs = AuditLog::count();

        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertSame($logs, AuditLog::count());

        $this->portalJson('POST', self::URL, ['consent' => true], $token)->assertOk();
        $given = $portalUser->fresh()->ecomm_consent_at;
        $this->travel(1)->minutes();
        $this->portalJson('POST', self::URL, ['consent' => true], $token)->assertOk();
        $this->assertEquals($given, $portalUser->fresh()->ecomm_consent_at);
        $this->assertSame($logs + 1, AuditLog::count());
    }

    public function test_consent_needs_a_published_text_but_withdrawing_never_does(): void
    {
        $portalUser = $this->portalMember([], ['ecomm_consent_at' => now()]);
        $token = $this->portalToken($portalUser);
        $this->travel(1)->minutes();
        $this->publishTerms(['version' => '2026-12', 'consent_body' => null, 'published_at' => now()]);

        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.terms.has_consent', false);
        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->portalJson('POST', self::URL, ['consent' => true], $token)
            ->assertUnprocessable()
            ->assertJsonPath('errors.consent.0', 'There is no consent text to agree to yet. Please ask your branch.');
        $this->assertNull($portalUser->fresh()->ecomm_consent_at);
    }

    public function test_it_needs_a_portal_token_and_a_boolean(): void
    {
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);

        $this->portalJson('POST', self::URL, ['consent' => true])->assertUnauthorized();
        $this->portalJson('POST', self::URL, ['consent' => true], $this->staffToken($this->admin))->assertUnauthorized();
        $this->portalJson('POST', self::URL, ['consent' => 'maybe'], $token)->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->portalJson('POST', self::URL, [], $token)->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->assertNull($portalUser->fresh()->ecomm_consent_at);
    }

    public function test_it_changes_only_the_signed_in_members_own_consent(): void
    {
        $mine = $this->portalMember();
        $other = $this->portalMember([], ['ecomm_consent_at' => now()]);

        $this->portalJson('POST', self::URL, ['consent' => false, 'portal_user_id' => $other->id, 'borrower_id' => $other->borrower_id], $this->portalToken($mine))->assertOk();

        $this->assertNotNull($other->fresh()->ecomm_consent_at);
    }
}
