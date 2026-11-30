<?php

namespace App\Services\Portal;

use App\Models\Borrower;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the consent to electronic notices from the portal account
 * (`portal_users.ecomm_consent_at`) to the member it belongs to
 * (`borrowers.ecomm_consent_at`), once, by the migration that then drops the
 * old column; `php artisan portal:move-ecomm-consent --dry-run` lists what it
 * will move while the old column exists.
 *
 * A member gets the date their portal account holds only while their own is
 * empty, with one audit row each as a system change (the value and date, the
 * old place), and the portal copy is cleared in the same transaction (a true
 * move). A former member (withdrawn or deceased) gets none: their consent
 * ended with the membership. Everyone else stays opted out. The old audit rows on the portal
 * accounts stay as they are. A second run moves nothing.
 */
final class EcommConsentMove
{
    /** @return array{moved: list<array{borrower_id: int, consented_at: string}>, kept: list<array{borrower_id: int, reason: string}>, done: bool} */
    public function run(bool $dryRun): array
    {
        if (! Schema::hasColumn('portal_users', 'ecomm_consent_at')) {
            return ['moved' => [], 'kept' => [], 'done' => true];
        }

        $moved = [];
        $kept = [];

        $rows = DB::table('portal_users')->whereNotNull('ecomm_consent_at')->orderBy('id')->get(['borrower_id', 'ecomm_consent_at']);

        foreach ($rows as $row) {
            $memberId = (int) $row->borrower_id;
            $consentedAt = (string) $row->ecomm_consent_at;

            if ($dryRun) {
                $member = DB::table('borrowers')->where('id', $memberId)->first(['ecomm_consent_at', 'status']);
                $reason = match (true) {
                    $member === null => 'no such member',
                    $member->ecomm_consent_at !== null => 'the member already holds a consent',
                    in_array($member->status, Borrower::FORMER_MEMBER_STATUSES, true) => 'a former member: the consent ended with the membership',
                    default => null,
                };
                $reason === null
                    ? $moved[] = ['borrower_id' => $memberId, 'consented_at' => $consentedAt]
                    : $kept[] = ['borrower_id' => $memberId, 'reason' => $reason];

                continue;
            }

            // A true move: the portal account's copy is cleared in the same
            // transaction, so a re-run after a failed deploy never copies back
            // a consent the member has withdrawn since.
            $wrote = DB::transaction(function () use ($memberId, $consentedAt): ?string {
                $member = Borrower::query()->lockForUpdate()->find($memberId);

                if ($member === null) {
                    return 'no such member';
                }

                $stillThere = DB::table('portal_users')->where('borrower_id', $memberId)->lockForUpdate()->value('ecomm_consent_at');
                DB::table('portal_users')->where('borrower_id', $memberId)->update(['ecomm_consent_at' => null]);

                if ($stillThere === null) {
                    return 'already moved';
                }

                if ($member->ecomm_consent_at !== null) {
                    return 'the member already holds a consent';
                }

                if (in_array($member->status, Borrower::FORMER_MEMBER_STATUSES, true)) {
                    return 'a former member: the consent ended with the membership';
                }

                Borrower::query()->whereKey($memberId)->update(['ecomm_consent_at' => $stillThere]);
                AuditLogService::log(
                    'ecomm_consent_moved',
                    $member,
                    null,
                    ['ecomm_consent' => true, 'consented_at' => $consentedAt, 'from' => 'portal account'],
                    'The member\'s consent to electronic notices, given on '.$consentedAt.', moved from their portal account to the member: system change',
                    asSystem: true,
                );

                return null;
            });

            $wrote === null
                ? $moved[] = ['borrower_id' => $memberId, 'consented_at' => $consentedAt]
                : $kept[] = ['borrower_id' => $memberId, 'reason' => $wrote];
        }

        return ['moved' => $moved, 'kept' => $kept, 'done' => false];
    }
}
