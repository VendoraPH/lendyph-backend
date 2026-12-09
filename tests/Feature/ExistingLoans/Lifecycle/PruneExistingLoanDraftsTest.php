<?php

namespace Tests\Feature\ExistingLoans\Lifecycle;

use App\Models\AuditLog;
use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * `existing-loans:prune-drafts` (plan §2.2): drafts unused for 90 days are
 * deleted, with their reconciliation adjustments, daily at 03:50 Manila. A
 * registered, discarded or voided registration is never touched, and the
 * audit row names no member.
 */
class PruneExistingLoanDraftsTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_drafts_unused_for_90_days_go_and_everything_else_stays(): void
    {
        $stale = $this->draft(['external_loan_no' => 'OLD-0001']);
        ExistingLoanAdjustment::query()->create([
            'registration_id' => $stale,
            'component' => 'interest',
            'computed' => '720.00',
            'recorded' => '700.00',
            'difference' => '-20.00',
            'reason' => 'The card shows a rebate.',
            'approved_by' => $this->admin->id,
        ]);
        $recent = $this->draft(['external_loan_no' => 'OLD-0002']);
        $discarded = $this->startDraft();
        $this->deleteJson("/api/existing-loans/registrations/{$discarded}")->assertOk();
        $registered = (int) $this->registered(['external_loan_no' => 'OLD-0003'])->registration_id;

        $this->lastUsed($stale, '2026-09-09 09:00');
        $this->lastUsed($recent, '2026-09-11 09:00');
        $this->lastUsed($discarded, '2026-01-01 09:00');
        $this->lastUsed($registered, '2026-01-01 09:00');

        $this->assertSame(0, Artisan::call('existing-loans:prune-drafts', ['--dry-run' => true]));
        $this->assertStringContainsString('Would delete 1 existing loan draft unused for 90 days.', Artisan::output());
        $this->assertTrue(ExistingLoanRegistration::query()->whereKey($stale)->exists());
        $this->assertSame(0, AuditLog::query()->where('action', 'existing_loan_drafts_pruned')->count());

        $this->assertSame(0, Artisan::call('existing-loans:prune-drafts'));

        $this->assertFalse(ExistingLoanRegistration::query()->whereKey($stale)->exists());
        $this->assertSame(0, ExistingLoanAdjustment::query()->where('registration_id', $stale)->count());
        $this->assertEqualsCanonicalizing(
            [$recent, $discarded, $registered],
            ExistingLoanRegistration::query()->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        $audit = AuditLog::query()->where('action', 'existing_loan_drafts_pruned')->sole();
        $this->assertNull($audit->user_id);
        $this->assertSame("Deleted 1 existing loan draft unused for 90 days (draft #{$stale}).", $audit->description);
        $this->assertStringNotContainsString($this->member->last_name, json_encode([$audit->description, $audit->old_values, $audit->new_values], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('OLD-0001', json_encode([$audit->description, $audit->old_values, $audit->new_values], JSON_THROW_ON_ERROR));

        // Nothing left to prune: no second row.
        $this->assertSame(0, Artisan::call('existing-loans:prune-drafts'));
        $this->assertSame(1, AuditLog::query()->where('action', 'existing_loan_drafts_pruned')->count());
    }

    public function test_a_draft_that_fails_is_skipped_and_listed_and_the_others_are_still_deleted_and_audited(): void
    {
        $first = $this->startDraft();
        $failing = $this->startDraft();
        $last = $this->startDraft();
        foreach ([$first, $failing, $last] as $id) {
            $this->lastUsed($id, '2026-08-01 09:00');
        }

        ExistingLoanRegistration::deleting(function (ExistingLoanRegistration $draft) use ($failing): void {
            if ((int) $draft->id === $failing) {
                throw new RuntimeException('Lock wait timeout exceeded');
            }
        });

        $this->assertSame(1, Artisan::call('existing-loans:prune-drafts'));
        $this->assertStringContainsString("Skipped draft #{$failing}: could not be deleted; it is tried again on the next run.", Artisan::output());

        $this->assertFalse(ExistingLoanRegistration::query()->whereKey($first)->exists());
        $this->assertTrue(ExistingLoanRegistration::query()->whereKey($failing)->exists(), 'Its transaction rolled back.');
        $this->assertFalse(ExistingLoanRegistration::query()->whereKey($last)->exists());

        $audit = AuditLog::query()->where('action', 'existing_loan_drafts_pruned')->sole();
        $this->assertSame(
            "Deleted 2 existing loan drafts unused for 90 days (draft #{$first}, draft #{$last}). Skipped 1: draft #{$failing} (could not be deleted; it is tried again on the next run).",
            $audit->description,
        );
        $this->assertEquals([['draft_id' => $failing, 'reason' => 'could not be deleted; it is tried again on the next run']], $audit->new_values['skipped']);
    }

    public function test_it_runs_daily_at_0350_manila(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, 'existing-loans:prune-drafts'));

        $this->assertNotNull($event);
        $this->assertSame('50 3 * * *', $event->getExpression());
        $this->assertSame('Asia/Manila', $event->timezone instanceof \DateTimeZone ? $event->timezone->getName() : $event->timezone);
    }

    private function lastUsed(int $id, string $at): void
    {
        DB::table('existing_loan_registrations')->where('id', $id)->update(['updated_at' => Carbon::parse($at, 'Asia/Manila')]);
    }
}
