<?php

namespace App\Services\CreditScoring;

use App\Models\Borrower;
use App\Models\CreditApplicationProfile;
use App\Models\Loan;
use App\Services\ValidIdService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the engine may read about one member, loaded once, from every
 * branch: a member's history in another branch still counts. Read only.
 *
 * Only the columns a factor or a policy rule needs are selected, so the
 * member's personal traits (date of birth, sex, marital status, home, family
 * details) and share capital never reach the engine at all.
 *
 * - `loans`: every ever-released loan (released, ongoing, completed,
 *   defaulted, restructured).
 * - `inPlaceRestructuredLoanIds`: those of them restructured in place (an
 *   applied restructure adjustment), which keep their own status.
 * - `recoveredFromDefaultLoanIds`: those of them with a posted payment
 *   recorded while the loan was defaulted (`repayments.loan_status_before`),
 *   so a loan a recovery completed still counts as having ended badly.
 * - `periods`: their schedule rows, each with `allocations`, the principal
 *   and interest each posted payment put on it, in payment order.
 * - `profile`: the application details the score reads, counting only a
 *   profile that holds at least one detail
 *   (CreditApplicationProfile::DETAIL_FIELDS). An application is judged on
 *   its own details alone: its own profile, or none, never another loan's.
 *   A member's own score reads their most recent detailed profile on any
 *   loan, so one that records only the notice never hides earlier details.
 * - `noticeAcknowledged`: whether the application loan's own profile
 *   records the member's acknowledgement of the credit assessment notice.
 * - `noticeVersion`: the notice version that acknowledgement was given
 *   under, or null without one. PolicyFlags compares it with the current
 *   version, so an acknowledgement of an earlier notice raises the flag.
 * - `applicationLoan`: the loan being assessed, if any; it is never part of
 *   `loans`, which holds released loans only.
 */
final class MemberCreditData
{
    /**
     * @param  Collection<int, object>  $loans
     * @param  Collection<int, object>  $periods
     * @param  list<int>  $inPlaceRestructuredLoanIds
     * @param  list<int>  $recoveredFromDefaultLoanIds
     */
    public function __construct(
        public readonly object $member,
        public readonly Collection $loans,
        public readonly Collection $periods,
        public readonly array $inPlaceRestructuredLoanIds,
        public readonly bool $hasValidId,
        public readonly ?CreditApplicationProfile $profile,
        public readonly ?Loan $applicationLoan,
        public readonly Carbon $asOf,
        public readonly bool $noticeAcknowledged = false,
        public readonly ?string $noticeVersion = null,
        public readonly array $recoveredFromDefaultLoanIds = [],
    ) {}

    public static function load(int $borrowerId, ?Loan $applicationLoan = null, ?Carbon $asOf = null): self
    {
        $asOf = ($asOf ?? Carbon::today())->copy()->startOfDay();

        $member = DB::table('borrowers')
            ->where('id', $borrowerId)
            ->select([
                'id', 'branch_id', 'status', 'first_name', 'middle_name', 'last_name', 'suffix',
                'contact_number', 'monthly_income', 'date_hired', 'approved_at', 'created_at',
            ])
            ->first();

        abort_if($member === null, 404, "Member {$borrowerId} not found.");

        $loans = DB::table('loans')
            ->where('borrower_id', $borrowerId)
            ->whereIn('status', Loan::EVER_RELEASED_STATUSES)
            ->select([
                'id', 'status', 'branch_id', 'principal_amount', 'source_loan_id', 'write_off_amount',
                'imported_arrears_baseline', 'grace_period_days', 'released_at', 'restructured_at',
                'registration_source', 'registration_id',
            ])
            ->orderBy('id')
            ->get();

        $periods = self::periodsFor($loans->pluck('id')->all(), $loans->where('registration_source', Loan::REGISTRATION_SOURCE_EXISTING_LOAN)->values());

        $inPlaceRestructured = DB::table('loan_adjustments')
            ->whereIn('loan_id', $loans->pluck('id')->all())
            ->where('adjustment_type', 'restructure')
            ->where('status', 'applied')
            ->distinct()
            ->pluck('loan_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $recoveredFromDefault = DB::table('repayments')
            ->whereIn('loan_id', $loans->pluck('id')->all())
            ->where('status', 'posted')
            ->where('loan_status_before', 'defaulted')
            ->distinct()
            ->pluck('loan_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $own = $applicationLoan === null ? null : CreditApplicationProfile::query()->where('loan_id', $applicationLoan->id)->first();

        $hasValidId = DB::table('documents')
            ->where('documentable_type', Borrower::class)
            ->where('documentable_id', $borrowerId)
            ->where('type', ValidIdService::DOCUMENT_TYPE)
            ->exists();

        return new self(
            $member,
            $loans,
            $periods,
            $inPlaceRestructured,
            $hasValidId,
            $applicationLoan === null ? self::newestDetailedProfile($borrowerId) : ($own?->hasDetails() ? $own : null),
            $applicationLoan,
            $asOf,
            $own?->notice_acknowledged_at !== null,
            $own?->notice_acknowledged_at === null ? null : $own->notice_version,
            recoveredFromDefaultLoanIds: $recoveredFromDefault,
        );
    }

    public function fullName(): string
    {
        return trim(preg_replace('/\s+/', ' ', implode(' ', array_filter([
            $this->member->first_name,
            $this->member->middle_name,
            $this->member->last_name,
            $this->member->suffix,
        ]))));
    }

    /**
     * The loans that still owe: released, ongoing and defaulted. When a
     * restructure is being assessed, its source loan is left out, since the
     * new loan replaces it.
     *
     * @return Collection<int, object>
     */
    public function collectibleLoans(): Collection
    {
        $sourceId = $this->applicationLoan?->source_loan_id;

        return $this->loans
            ->filter(fn (object $loan) => in_array($loan->status, Loan::COLLECTIBLE_STATUSES, true))
            ->reject(fn (object $loan) => $sourceId !== null && (int) $loan->id === (int) $sourceId)
            ->values();
    }

    /**
     * Each period with the allocations that paid it, oldest first: a
     * registered existing loan's past payments (`historical_payments`, each
     * marked `historical`) before the posted payments. A registered loan's
     * period also carries `owed_at_registration`: its principal and interest
     * due in the schedule it was registered with, before any reconciliation
     * adjustment, in centavos (null on any other loan).
     *
     * @param  list<int>  $loanIds
     * @param  Collection<int, object>  $registered  the registered existing loans among them
     * @return Collection<int, object>
     */
    private static function periodsFor(array $loanIds, ?Collection $registered = null): Collection
    {
        if ($loanIds === []) {
            return collect();
        }

        $periods = DB::table('amortization_schedules')
            ->whereIn('loan_id', $loanIds)
            ->select([
                'id', 'loan_id', 'period_number', 'due_date', 'principal_due', 'interest_due', 'total_due',
                'principal_paid', 'interest_paid', 'status', 'closed_by_adjustment_id', 'closed_by_loan_id',
            ])
            ->orderBy('loan_id')
            ->orderBy('period_number')
            ->get();

        $allocations = DB::table('repayment_allocations')
            ->join('repayments', 'repayments.id', '=', 'repayment_allocations.repayment_id')
            ->whereIn('repayment_allocations.amortization_schedule_id', $periods->pluck('id')->all())
            ->where('repayments.status', 'posted')
            ->orderBy('repayments.payment_date')
            ->orderBy('repayments.id')
            ->select([
                'repayment_allocations.amortization_schedule_id',
                'repayment_allocations.principal',
                'repayment_allocations.interest',
                'repayments.payment_date',
            ])
            ->get()
            ->groupBy('amortization_schedule_id');

        [$historical, $owedAtRegistration] = self::registeredHistory($periods, $registered ?? collect());

        return $periods->map(function (object $period) use ($allocations, $historical, $owedAtRegistration) {
            $period->allocations = collect($historical[$period->id] ?? [])
                ->concat($allocations->get($period->id) ?? collect())
                ->values();
            $period->owed_at_registration = $owedAtRegistration[(int) $period->loan_id][(int) $period->period_number] ?? null;

            return $period;
        });
    }

    /**
     * A registered existing loan's past payments as allocations, by schedule
     * id, in payment order; and each period's principal and interest due as
     * registered (the adjusted schedule of the wizard's step 4, else the
     * engine's), by loan and period number, in centavos.
     *
     * @param  Collection<int, object>  $periods
     * @param  Collection<int, object>  $registered
     * @return array{0: array<int, list<object>>, 1: array<int, array<int, int>>}
     */
    private static function registeredHistory(Collection $periods, Collection $registered): array
    {
        if ($registered->isEmpty()) {
            return [[], []];
        }

        $scheduleIds = [];

        foreach ($periods as $period) {
            $scheduleIds[(int) $period->loan_id][(int) $period->period_number] = (int) $period->id;
        }

        $byPeriod = [];
        $payments = DB::table('historical_payments')
            ->whereIn('loan_id', $registered->pluck('id')->all())
            ->orderBy('loan_id')
            ->orderBy('sequence')
            ->get(['loan_id', 'payment_date', 'allocations']);

        foreach ($payments as $payment) {
            foreach ((array) json_decode((string) $payment->allocations, true) as $allocation) {
                $scheduleId = $scheduleIds[(int) $payment->loan_id][(int) ($allocation['period_number'] ?? 0)] ?? null;

                if ($scheduleId !== null) {
                    $byPeriod[$scheduleId][] = (object) [
                        'amortization_schedule_id' => $scheduleId,
                        'principal' => $allocation['principal'] ?? '0.00',
                        'interest' => $allocation['interest'] ?? '0.00',
                        'payment_date' => $payment->payment_date,
                        'historical' => true,
                    ];
                }
            }
        }

        $owed = [];
        $registrations = DB::table('existing_loan_registrations')
            ->whereIn('id', $registered->pluck('registration_id')->filter()->all())
            ->get(['id', 'loan_id', 'payload', 'original_schedule']);

        foreach ($registrations as $registration) {
            $payload = (array) json_decode((string) $registration->payload, true);
            $rows = $payload['schedule']['rows'] ?? null;
            $rows = is_array($rows) ? $rows : (array) json_decode((string) $registration->original_schedule, true);

            foreach ($rows as $row) {
                $owed[(int) $registration->loan_id][(int) ($row['period_number'] ?? 0)] = Centavos::of($row['principal_due'] ?? 0) + Centavos::of($row['interest_due'] ?? 0);
            }
        }

        return [$byPeriod, $owed];
    }

    /**
     * The member's most recent profile, on any of their loans, that holds at
     * least one detail.
     */
    private static function newestDetailedProfile(int $borrowerId): ?CreditApplicationProfile
    {
        return CreditApplicationProfile::query()
            ->whereIn('loan_id', DB::table('loans')->where('borrower_id', $borrowerId)->select('id'))
            ->where(function ($any) {
                foreach (CreditApplicationProfile::DETAIL_FIELDS as $field) {
                    $any->orWhereNotNull($field);
                }
            })
            ->orderByDesc('loan_id')
            ->first();
    }
}
