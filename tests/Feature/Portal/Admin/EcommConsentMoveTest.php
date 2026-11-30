<?php

namespace Tests\Feature\Portal\Admin;

use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\PortalUser;
use App\Services\Portal\EcommConsentMove;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Portal\PortalTestHelpers;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * The move of the consent from portal accounts to members (2026-11-30): each
 * portal consent goes to its member with a system audit row, a member who
 * already holds one keeps it, everyone else stays opted out, the dry run
 * writes nothing and a second run moves nothing. Runs DDL, so it isn't
 * wrapped in a transaction.
 */
class EcommConsentMoveTest extends TestCase
{
    use PortalTestHelpers, SetupLendyPH;

    protected bool $wrapsEachTestInTransaction = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->enablePortal();
    }

    public function test_rolling_back_refuses_while_a_member_without_a_portal_account_holds_a_consent(): void
    {
        $member = Borrower::factory()->create(['status' => 'active', 'ecomm_consent_at' => now()]);
        $migration = require base_path('database/migrations/2026_11_30_100000_move_ecomm_consent_to_members.php');

        try {
            $migration->down();
            $this->fail('down() went ahead.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1 member(s) without a portal account hold a consent', $e->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('borrowers', 'ecomm_consent_at'));
        $this->assertNotNull($member->fresh()->ecomm_consent_at);
        Borrower::query()->whereKey($member->id)->update(['ecomm_consent_at' => null]);
    }

    public function test_portal_consents_move_to_their_members_once(): void
    {
        $this->assertTrue(Schema::hasColumn('borrowers', 'ecomm_consent_at'));
        $this->assertFalse(Schema::hasColumn('portal_users', 'ecomm_consent_at'), 'The portal column is gone: one source.');

        // As before the move.
        Schema::table('portal_users', fn (Blueprint $table) => $table->timestamp('ecomm_consent_at')->nullable());

        try {
            $consented = $this->portalMember();
            $already = $this->portalMember(['ecomm_consent_at' => '2026-11-20 09:00:00']);
            $optedOut = $this->portalMember();
            $former = $this->portalMember(['status' => 'withdrawn']);
            DB::table('portal_users')->whereIn('id', [$consented->id, $already->id, $former->id])->update(['ecomm_consent_at' => '2026-11-25 10:30:00']);
            $logs = AuditLog::count();

            $this->artisan('portal:move-ecomm-consent', ['--dry-run' => true])->expectsOutputToContain('Would move 1 consent(s); 2 left as they are.')->assertSuccessful();
            $this->assertSame($logs, AuditLog::count());
            $this->assertNull($consented->borrower->fresh()->ecomm_consent_at);

            $result = app(EcommConsentMove::class)->run(false);

            $this->assertCount(1, $result['moved']);
            $this->assertSame('2026-11-25 10:30:00', $consented->borrower->fresh()->ecomm_consent_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-11-20 09:00:00', $already->borrower->fresh()->ecomm_consent_at->format('Y-m-d H:i:s'), 'A member\'s own consent is kept.');
            $this->assertNull($optedOut->borrower->fresh()->ecomm_consent_at, 'Opted out stays the default.');
            $this->assertNull($former->borrower->fresh()->ecomm_consent_at, 'A former member\'s consent ended with the membership.');

            $row = AuditLog::query()->where('action', 'ecomm_consent_moved')->latest('id')->firstOrFail();
            $this->assertSame(Borrower::class, $row->auditable_type);
            $this->assertSame($consented->borrower_id, $row->auditable_id);
            $this->assertNull($row->user_id, 'A system change.');
            $this->assertSame('portal account', $row->new_values['from']);
            $this->assertSame($logs + 1, AuditLog::count());

            $this->assertSame(0, DB::table('portal_users')->whereNotNull('ecomm_consent_at')->count(), 'A true move: the portal copies are cleared.');

            // A withdrawal after the move is never undone by a re-run.
            Borrower::query()->whereKey($consented->borrower_id)->update(['ecomm_consent_at' => null]);
            $this->assertCount(0, app(EcommConsentMove::class)->run(false)['moved'], 'A second run moves nothing.');
            $this->assertNull($consented->borrower->fresh()->ecomm_consent_at);
            $this->assertSame($logs + 1, AuditLog::count());
        } finally {
            Schema::table('portal_users', fn (Blueprint $table) => $table->dropColumn('ecomm_consent_at'));
            PortalUser::query()->delete();
        }
    }
}
