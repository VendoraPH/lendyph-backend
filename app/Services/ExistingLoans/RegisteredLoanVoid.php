<?php

namespace App\Services\ExistingLoans;

use App\Models\AmortizationSchedule;
use App\Models\BillableEvent;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Models\LoanAdjustment;
use App\Models\Repayment;
use App\Models\User;
use App\Services\Accounting\AutomaticPoster;
use App\Services\Accounting\Money;
use App\Services\AuditLogService;
use App\Services\Billing\BillableEvents;
use App\Services\CollateralAttacher;
use App\Services\LoanWriteTransaction;
use Illuminate\Validation\ValidationException;

/**
 * Voiding a registered existing loan (Existing Loans plan §3.7): a loan the
 * wizard registered, voided by a `loans:void` holder while it has no activity
 * in Lendy, so a loan entered by mistake can be taken back.
 *
 * Activity is anything Lendy recorded on the loan after it was registered:
 * - a payment (any receipt, a voided one included, since it is on the record);
 * - an adjustment of any kind or status (a waiver, a balance adjustment, a
 *   restructure in place or a term extension, requested or decided);
 * - a penalty Lendy charged (a period with `penalty_months`; the penalties
 *   recorded at registration never set it);
 * - a restructure application naming it as its source.
 * With any of those the void is refused (422, `loan`), naming what was
 * found, and staff correct the loan with a balance adjustment instead.
 *
 * Otherwise, in one LoanWriteTransaction:
 * - the collateral rows the loan holds, then the loan row, are locked in id
 *   order (the standing lock order), and the status and activity are read
 *   again under them;
 * - the registration row is locked and must still be `registered`;
 * - the opening-position journal (source `existing_loan`), when one posted, is
 *   reversed through JournalPoster, dated today;
 * - the registration charge gets its linked reversal (BillableEvents); the
 *   charge itself is never deleted, and the CRM decides any credit;
 * - the loan becomes `void`, which frees whatever it pledged, and the
 *   registration `voided`;
 * - one audit row, in words.
 * A collision answers 409, never 500.
 */
final class RegisteredLoanVoid
{
    public const NOT_VOIDABLE_STATUS = 'Only a registered existing loan that is still being repaid can be voided.';

    public function __construct(
        private readonly AutomaticPoster $poster,
        private readonly BillableEvents $events,
    ) {}

    /**
     * @throws ValidationException 422 on `loan` when the loan has activity or isn't being repaid
     */
    public function void(Loan $loan, User $user): Loan
    {
        $this->assertVoidable($loan);

        $heldBefore = CollateralAttacher::heldBy($loan);

        return LoanWriteTransaction::run(function () use ($loan, $user, $heldBefore): Loan {
            CollateralAttacher::lock($heldBefore);

            $locked = Loan::query()->whereKey($loan->getKey())->lockForUpdate()->first();

            if ($locked === null || ! in_array($locked->status, Loan::ACTIVE_STATUSES, true) || CollateralAttacher::heldBy($locked) !== $heldBefore) {
                throw LoanWriteTransaction::conflict();
            }

            $registration = ExistingLoanRegistration::query()->whereKey($locked->registration_id)->lockForUpdate()->first();

            if ($registration === null || $registration->status !== ExistingLoanRegistration::STATUS_REGISTERED) {
                throw LoanWriteTransaction::conflict();
            }

            $this->assertNoActivity($locked);

            $display = (string) $locked->displayNumber();
            $journal = $this->poster->reverseFor($locked, 'existing_loan', $user->id, 'Void of registered existing loan '.$display);

            $charge = BillableEvent::query()
                ->where('event_type', BillableEvent::EXISTING_LOAN_REGISTRATION)
                ->where('loan_id', $locked->id)
                ->where('entry', 'charge')
                ->first();
            $reversal = $charge === null ? null : $this->events->reverse($charge);

            $before = (string) $locked->status;

            AuditLogService::withoutModelAuditing(fn () => $locked->update(['status' => 'void']));

            $registration->fill([
                'status' => ExistingLoanRegistration::STATUS_VOIDED,
                'updated_by' => $user->id,
            ])->save();

            AuditLogService::log(
                action: 'existing_loan_voided',
                auditable: $locked,
                oldValues: ['status' => $before],
                newValues: [
                    'status' => 'void',
                    'registration_status' => ExistingLoanRegistration::STATUS_VOIDED,
                    'opening_position_reversed' => $journal !== null,
                    'registration_charge_reversed' => $reversal !== null,
                ],
                description: sprintf(
                    'Registered existing loan %s voided: %s; %s.',
                    $display,
                    $journal === null
                        ? 'no opening position had posted to the books'
                        : 'its opening position was reversed by journal '.$journal->journal_no,
                    $reversal === null
                        ? 'it carried no registration charge'
                        : 'its registration charge of '.Money::format(abs((int) $charge->list_amount_centavos)).' was reversed',
                ),
                userId: $user->id,
            );

            return $locked;
        });
    }

    /** Checked before the transaction, and again under its locks. */
    private function assertVoidable(Loan $loan): void
    {
        if (! in_array($loan->status, Loan::ACTIVE_STATUSES, true)) {
            throw ValidationException::withMessages(['loan' => [self::NOT_VOIDABLE_STATUS]]);
        }

        $this->assertNoActivity($loan);
    }

    private function assertNoActivity(Loan $loan): void
    {
        $found = $this->activity($loan);

        if ($found === []) {
            return;
        }

        throw ValidationException::withMessages(['loan' => [sprintf(
            'Existing loan %s already has %s recorded in Lendy, so it can\'t be voided. Correct it with a balance adjustment instead.',
            $loan->displayNumber(),
            self::listOf($found),
        )]]);
    }

    /**
     * What Lendy recorded on the loan since it was registered, in words.
     *
     * @return list<string>
     */
    public function activity(Loan $loan): array
    {
        $id = (int) $loan->getKey();
        $found = [];

        if (Repayment::query()->where('loan_id', $id)->exists()) {
            $found[] = 'a payment';
        }

        if (LoanAdjustment::query()->where('loan_id', $id)->exists()) {
            $found[] = 'an adjustment';
        }

        if (AmortizationSchedule::query()->where('loan_id', $id)->where('penalty_months', '>', 0)->exists()) {
            $found[] = 'a penalty';
        }

        if (Loan::query()->where('source_loan_id', $id)->exists()) {
            $found[] = 'a restructure';
        }

        return $found;
    }

    /** @param  list<string>  $items */
    private static function listOf(array $items): string
    {
        if (count($items) === 1) {
            return $items[0];
        }

        return implode(', ', array_slice($items, 0, -1)).' and '.$items[array_key_last($items)];
    }
}
