<?php

namespace Tests\Feature\Portal\Auth;

use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\PortalTermsVersion;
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

        $this->assertFalse($portalUser->borrower->fresh()->acceptsElectronicNotices());
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()
            ->assertJsonPath('data.account.ecomm_consent', false)
            ->assertJsonPath('data.terms.has_consent', true);

        $this->portalJson('POST', self::URL, $this->give(), $token)->assertOk()->assertJsonPath('data.ecomm_consent', true);
        $this->assertTrue($portalUser->borrower->fresh()->acceptsElectronicNotices());

        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertNull($portalUser->borrower->fresh()->ecomm_consent_at);
        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.account.ecomm_consent', false);

        $this->travel(1)->minutes();
        $this->portalJson('POST', self::URL, $this->give(), $token)->assertOk()->assertJsonPath('data.ecomm_consent', true);
        $this->assertTrue($portalUser->borrower->fresh()->acceptsElectronicNotices());

        $rows = AuditLog::query()->where('portal_user_id', $portalUser->id)->whereIn('action', ['ecomm_consent_given', 'ecomm_consent_withdrawn'])->orderBy('id')->get();
        $this->assertSame(['ecomm_consent_given', 'ecomm_consent_withdrawn', 'ecomm_consent_given'], $rows->pluck('action')->all());
        $this->assertSame(['ecomm_consent' => false], $rows[0]->old_values);
        $this->assertSame(true, $rows[0]->new_values['ecomm_consent']);
        $this->assertNotEmpty($rows[0]->new_values['terms_version']);
        $this->assertEquals(['ecomm_consent' => false, 'channel' => 'portal'], $rows[1]->new_values);
        foreach ($rows as $row) {
            $this->assertSame('member', $row->actor_type);
            $this->assertNull($row->user_id);
            $this->assertSame(Borrower::class, $row->auditable_type);
        }
    }

    public function test_sending_the_current_choice_writes_nothing(): void
    {
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);
        $logs = AuditLog::count();

        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertSame($logs, AuditLog::count());

        $this->portalJson('POST', self::URL, $this->give(), $token)->assertOk();
        $given = $portalUser->borrower->fresh()->ecomm_consent_at;
        $this->travel(1)->minutes();
        $this->portalJson('POST', self::URL, $this->give(), $token)->assertOk();
        $this->assertEquals($given, $portalUser->borrower->fresh()->ecomm_consent_at);
        $this->assertSame($logs + 1, AuditLog::count());
    }

    public function test_consent_needs_a_published_text_but_withdrawing_never_does(): void
    {
        $portalUser = $this->portalMember(['ecomm_consent_at' => now()]);
        $token = $this->portalToken($portalUser);
        $this->travel(1)->minutes();
        $this->publishTerms(['version' => '2026-12', 'consent_body' => null, 'published_at' => now()]);

        $this->portalJson('GET', '/api/portal/auth/me', [], $token)->assertOk()->assertJsonPath('data.terms.has_consent', false);
        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->portalJson('POST', self::URL, $this->give(), $token)
            ->assertUnprocessable()
            ->assertJsonPath('errors.consent.0', 'There is no consent text to agree to yet. Please ask your branch.');
        $this->assertNull($portalUser->borrower->fresh()->ecomm_consent_at);
    }

    /** @return array{consent: true, version: string} */
    private function give(): array
    {
        return ['consent' => true, 'version' => (string) PortalTermsVersion::current()?->version];
    }

    public function test_giving_names_the_current_version_the_member_read(): void
    {
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);

        $this->portalJson('POST', self::URL, ['consent' => true], $token)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->portalJson('POST', self::URL, ['consent' => true, 'version' => 'old'], $token)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertNull($portalUser->borrower->fresh()->ecomm_consent_at);
    }

    public function test_while_new_terms_are_owed_a_member_can_withdraw_but_not_give(): void
    {
        $portalUser = $this->portalMember(['ecomm_consent_at' => now()]);
        $token = $this->portalToken($portalUser);
        $this->travel(1)->minutes();
        $terms = $this->publishTerms(['version' => '2026-12', 'requires_reacceptance' => true, 'published_at' => now()]);

        $this->portalJson('POST', self::URL, ['consent' => true, 'version' => $terms->version], $token)
            ->assertUnprocessable()->assertJsonPath('errors.consent.0', 'Please read and accept the updated terms first.');
        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk()->assertJsonPath('data.ecomm_consent', false);
        $this->assertNull($portalUser->borrower->fresh()->ecomm_consent_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ecomm_consent_withdrawn', 'portal_user_id' => $portalUser->id]);
    }

    public function test_unticking_the_consent_on_the_updated_terms_withdraws_it(): void
    {
        foreach ([true, false] as $owed) {
            $portalUser = $this->portalMember(['ecomm_consent_at' => now()]);
            $token = $this->portalToken($portalUser);
            $this->travel(1)->minutes();
            $terms = $owed ? $this->publishTerms(['version' => uniqid('v'), 'requires_reacceptance' => true, 'published_at' => now()]) : PortalTermsVersion::current();

            $this->portalJson('POST', '/api/portal/auth/terms/accept', ['version' => $terms->version, 'ecomm_consent' => false], $token)->assertOk();

            $this->assertNull($portalUser->borrower->fresh()->ecomm_consent_at, $owed ? 'owed' : 'already accepted');
            $this->assertSame(1, AuditLog::query()->where('portal_user_id', $portalUser->id)->where('action', 'ecomm_consent_withdrawn')->count());

            // Leaving it out changes nothing.
            $again = $this->portalMember(['ecomm_consent_at' => now()]);
            $this->portalJson('POST', '/api/portal/auth/terms/accept', ['version' => $terms->version], $this->portalToken($again))->assertOk();
            $this->assertNotNull($again->borrower->fresh()->ecomm_consent_at);
        }
    }

    public function test_giving_has_a_daily_cap_and_withdrawing_never_does(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);

        for ($day = 0; $day < 10; $day++) {
            $this->portalJson('POST', self::URL, $this->give(), $token)->assertOk();
            $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk();
            $this->travel(61)->seconds();
            $this->portalJson('POST', self::URL, $this->give(), $token)->assertOk();
            $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk();
            $this->travel(61)->seconds();
        }

        $this->portalJson('POST', self::URL, $this->give(), $token)->assertStatus(429);
        $this->portalJson('POST', self::URL, ['consent' => false], $token)->assertOk();
    }

    public function test_the_consent_has_its_own_limit_with_no_daily_cap(): void
    {
        $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($route) => $route->getName() === 'portal.auth.ecomm-consent');

        $this->assertContains('throttle:portal-consent', $route->gatherMiddleware());
        $this->assertNotContains('throttle:portal-writes', $route->gatherMiddleware());
    }

    public function test_it_needs_a_portal_token_and_a_boolean(): void
    {
        $portalUser = $this->portalMember();
        $token = $this->portalToken($portalUser);

        $this->portalJson('POST', self::URL, $this->give())->assertUnauthorized();
        $this->portalJson('POST', self::URL, $this->give(), $this->staffToken($this->admin))->assertUnauthorized();
        $this->portalJson('POST', self::URL, ['consent' => 'maybe'], $token)->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->portalJson('POST', self::URL, [], $token)->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->assertNull($portalUser->borrower->fresh()->ecomm_consent_at);
    }

    public function test_it_changes_only_the_signed_in_members_own_consent(): void
    {
        $mine = $this->portalMember();
        $other = $this->portalMember(['ecomm_consent_at' => now()]);

        $this->portalJson('POST', self::URL, ['consent' => false, 'portal_user_id' => $other->id, 'borrower_id' => $other->borrower_id], $this->portalToken($mine))->assertOk();

        $this->assertNotNull($other->borrower->fresh()->ecomm_consent_at);
    }
}
