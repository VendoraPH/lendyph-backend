<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\Borrower;
use App\Models\Document;
use App\Models\ExistingLoanAdjustment;
use App\Models\ExistingLoanRegistration;
use App\Models\HistoricalPayment;
use App\Models\HistoricalPenaltyCharge;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\AuditLogService;
use App\Services\Billing\BillableEvents;
use App\Services\Billing\ExistingLoanBilling;
use App\Services\Branches\BranchWriteGuard;
use App\Services\Branches\MemberLock;
use App\Services\CollateralAttacher;
use App\Services\CsvImport\ImportedLoanWriter;
use App\Services\ExistingLoans\ExistingLoanNumbers;
use App\Services\ExistingLoans\LoanNumberDuplicates;
use App\Services\ExistingLoans\PossibleDuplicateLoan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The Existing Loans Registration wizard's writes (plan §5): drafts, step
 * saves, reconciliation, documented adjustments, and Confirm & Save.
 *
 * Every figure comes from the replay (RegistrationReplay): the browser
 * computes nothing. A draft is never a loan; Confirm & Save writes the loan,
 * its schedule, its history, its opening-position journal (D4), its one
 * billable event (D6) and its audit row in ONE transaction, or nothing.
 */
final class RegistrationRegistrar
{
    public const BALANCES_CHANGED = 'The balances changed since they were compared with your record (a loan product setting may have changed). Open the Reconciliation step, compare them again, then save.';

    public const CONFLICT = 'Another registration of this loan was saved at the same moment. Reload and check the loan before trying again.';

    public const NOT_RECONCILED = 'Compare the balances with your record on the Reconciliation step before saving.';

    public const FULLY_PAID = 'The payments entered pay this loan in full. Only active loans can be registered.';

    public const DISCARDED = 'This draft was discarded, so it can\'t be changed.';

    public const REGISTERED = 'This loan is already registered. Corrections go through the loan\'s adjustments.';

    public const NO_LONGER_A_DRAFT = 'This draft was registered or discarded while you were changing it. Reload it to see where it stands.';

    public const KEY_USED_ELSEWHERE = 'This Idempotency-Key was already used to register another loan. Save again with a new key.';

    public const KEY_OTHER_ANSWER = 'This Idempotency-Key was already used with a different answer about the opening balances. Save again with a new key.';

    /** A deadlock or lock wait while saving, such as two loans confirmed at once (RegistrationTransaction). */
    public const BUSY = 'Another registration was being saved at that moment. Save again.';

    public const CHANGED_WHILE_SAVING = 'This draft changed while it was being saved. Reload and try again.';

    public const MEMBER_FIRST = 'Fill in the Member step first.';

    public const DEDUCTIONS_CHANGED = 'The fees deducted from proceeds changed since the balances were compared with your record (a Settings → Fees rule may have changed). Open the Fees step and check them, then compare the balances again.';

    public const MEMBER_CHANGED = 'This member changed while the loan was being saved. Reload and try again.';

    /**
     * Every wizard 409 carries one of these `code`s beside its `message`
     * (conflict()), so the screen acts on the code, never the sentence.
     */
    public const CODE_ALREADY_REGISTERED = 'registration_already_registered';

    public const CODE_BUSY = 'registration_busy';

    public const CODE_FEES_CHANGED = 'registration_fees_changed';

    public const CODE_BALANCES_CHANGED = 'registration_balances_changed';

    public const CODE_LOAN_NO_TAKEN = 'registration_loan_no_taken';

    public const CODE_CHANGED_WHILE_SAVING = 'registration_changed_while_saving';

    public const CODE_MEMBER_CHANGED = 'registration_member_changed';

    public const CODE_NOT_A_DRAFT = 'registration_not_a_draft';

    /**
     * Step 2's stored acknowledgement of likely duplicates: the ids of the
     * loans "Save anyway" was chosen beside (PossibleDuplicateLoan).
     */
    public const DUPLICATE_CONFIRMED = 'duplicate_confirmed_ids';

    /** The step-2 fields that change the schedule the engine makes. */
    private const SCHEDULE_FIELDS = ['loan_product_id', 'principal_amount', 'interest_rate', 'term', 'frequency', 'date_released', 'first_payment_date', 'scb_amount'];

    public function __construct(
        private readonly RegistrationPlanner $planner,
        private readonly RegistrationReplay $replay,
        private readonly RegisteredLoanWriter $writer,
        private readonly ExistingLoanBilling $billing,
        private readonly OpeningPosition $openingPosition,
        private readonly BranchWriteGuard $branches,
        private readonly RegistrationSecurity $security,
        private readonly RegistrationCatalogFees $catalog,
        private readonly ExistingLoanNumbers $numbers,
    ) {}

    public function start(User $user): ExistingLoanRegistration
    {
        return DB::transaction(function () use ($user): ExistingLoanRegistration {
            $registration = ExistingLoanRegistration::query()->create([
                'status' => ExistingLoanRegistration::STATUS_DRAFT,
                'created_by' => $user->id,
                'updated_by' => $user->id,
                'payload' => [],
            ]);

            AuditLogService::log(
                action: 'existing_loan_draft_started',
                auditable: $registration,
                description: "Existing loan draft #{$registration->id} started",
                userId: $user->id,
            );

            return $registration;
        });
    }

    /**
     * Save one step's entries, after its own rules and how it fits the steps
     * already saved. A change to the terms in step 2 regenerates the
     * schedule: adjusted rows are dropped, and past payments are kept and
     * re-allocated by the next replay, never edited (plan §3.1).
     *
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>> notices for the screen
     *
     * @throws ValidationException
     */
    public function saveStep(ExistingLoanRegistration $registration, string $step, array $input, User $user): array
    {
        $this->assertEditable($registration);

        if ($step === 'reconciliation') {
            $this->reconcile($registration, $input, $user);

            return [];
        }

        $validated = RegistrationSteps::validate($step, $input, $user);

        // Merged into the row as read under its lock, so two saves of one
        // draft at the same moment each keep the other's step.
        return DB::transaction(function () use ($registration, $step, $validated, $user): array {
            $registration = $this->lockedDraft($registration->id);
            $payload = $registration->payload ?? [];
            $notices = [];
            $columns = [];

            switch ($step) {
                case 'member':
                    $member = Borrower::query()->findOrFail((int) $validated['borrower_id'], ['id', 'branch_id']);
                    $payload['member'] = ['borrower_id' => (int) $member->id];
                    $columns = ['borrower_id' => $member->id, 'branch_id' => $member->branch_id];
                    break;

                case 'details':
                    $details = $this->details($validated, $user);
                    $details[self::DUPLICATE_CONFIRMED] = $this->checkDuplicate(
                        $registration->borrower_id === null ? null : (int) $registration->borrower_id,
                        $details,
                        (bool) ($validated[PossibleDuplicateLoan::CONFIRM_FIELD] ?? false),
                    );
                    $previous = $payload['details'] ?? null;
                    $payload['details'] = $details;
                    $columns = ['as_of_date' => $details['as_of_date']];

                    if ($previous !== null && $this->scheduleChanged($previous, $details)) {
                        $hadRows = ($payload['schedule']['rows'] ?? null) !== null;
                        unset($payload['schedule']);
                        $notices[] = [
                            'code' => 'schedule_changed',
                            'message' => 'The terms changed, so the schedule was made again from them. Past payments are kept and allocated again on the new schedule; review them before saving.',
                            'adjusted_rows_discarded' => $hadRows,
                            'payments_reallocated' => count($payload['payments']['payments'] ?? []),
                        ];
                    }

                    // Checked here so step 2 answers the rate range, the
                    // engine's refusals and the First Payment Date on its own
                    // fields.
                    $this->planner->engineRows($this->planner->stub($this->product($details), $details), $details);
                    $this->checkSecurity($registration, $details, $user);
                    break;

                case 'fees':
                    $payload['fees'] = ['items' => $this->fees($validated['items'], $payload['details'] ?? null)];
                    break;

                case 'schedule':
                    $payload['schedule'] = ['rows' => $validated['rows'] === null ? null : $this->scheduleRows($registration, $validated['rows'])];
                    break;

                case 'payments':
                    $payload['payments'] = $this->payments($validated, $payload);
                    break;
            }

            $registration->fill([
                ...$columns,
                'payload' => $payload,
                'updated_by' => $user->id,
                // Any change needs the balances compared again.
                'confirmed_figures' => null,
                'recorded_figures' => null,
            ])->save();

            AuditLogService::log(
                action: 'existing_loan_draft_step_saved',
                auditable: $registration,
                description: sprintf('Existing loan draft #%d: %s saved', $registration->id, RegistrationPlanner::STEP_WORDS[$step]),
                userId: $user->id,
            );

            return $notices;
        });
    }

    /**
     * The replay's figures for the draft as saved. Writes nothing.
     *
     * @return array{plan: RegistrationPlan, replay: array<string, mixed>}
     *
     * @throws ValidationException
     */
    public function replay(ExistingLoanRegistration $registration, User $user): array
    {
        if ($registration->status === ExistingLoanRegistration::STATUS_REGISTERED) {
            throw self::conflict(self::registeredAs($registration), self::CODE_ALREADY_REGISTERED);
        }

        $plan = $this->planner->plan($registration, $user);

        return ['plan' => $plan, 'replay' => $this->replay->run($plan, $registration->id, $user, $this->adjustmentsOf($registration))];
    }

    /**
     * A documented reconciliation adjustment on one component (plan §2.5):
     * `computed` is the replay's figure before any adjustment. Replaces the
     * component's earlier one.
     *
     * @param  array{component: string, recorded: string, reason: string, document_id: int}  $validated
     *
     * @throws ValidationException
     */
    public function saveAdjustment(ExistingLoanRegistration $registration, array $validated, User $user): ExistingLoanAdjustment
    {
        $this->assertEditable($registration);

        $document = Document::query()->find((int) $validated['document_id'], ['id', 'documentable_type', 'documentable_id']);

        if ($document === null
            || $document->documentable_type !== Borrower::class
            || (int) $document->documentable_id !== (int) $registration->borrower_id) {
            throw ValidationException::withMessages(['document_id' => ['Attach one of this member\'s documents: upload it on the member\'s Documents tab first.']]);
        }

        $replay = $this->replay($registration, $user)['replay'];
        $component = (string) $validated['component'];
        $computed = self::signedCentavos((string) $replay['before'][RegistrationReplay::COMPONENT_FIGURES[$component]]);
        $recorded = (int) Money::toCentavos((string) $validated['recorded']);

        return DB::transaction(function () use ($registration, $component, $computed, $recorded, $validated, $document, $user): ExistingLoanAdjustment {
            $registration = $this->lockedDraft($registration->id);
            $existing = ExistingLoanAdjustment::query()
                ->where('registration_id', $registration->id)
                ->where('component', $component)
                ->lockForUpdate()
                ->first();

            $old = $existing === null ? null : [
                'recorded' => $existing->recorded,
                'difference' => $existing->difference,
                'reason' => $existing->reason,
            ];

            $adjustment = $existing ?? new ExistingLoanAdjustment([
                'registration_id' => $registration->id,
                'component' => $component,
            ]);

            $adjustment->fill([
                'computed' => ImportedLoanWriter::pesos($computed),
                'recorded' => ImportedLoanWriter::pesos($recorded),
                'difference' => ImportedLoanWriter::pesos($recorded - $computed),
                'reason' => trim((string) $validated['reason']),
                'document_id' => $document->id,
                'approved_by' => $user->id,
            ])->save();

            $registration->fill(['confirmed_figures' => null, 'recorded_figures' => null, 'updated_by' => $user->id])->save();

            AuditLogService::log(
                action: 'existing_loan_adjustment_saved',
                auditable: $adjustment,
                oldValues: $old,
                newValues: [
                    'computed' => $adjustment->computed,
                    'recorded' => $adjustment->recorded,
                    'difference' => $adjustment->difference,
                    'reason' => $adjustment->reason,
                ],
                description: sprintf(
                    'Existing loan draft #%d: %s adjusted from %s to %s (a difference of %s)',
                    $registration->id,
                    ExistingLoanAdjustment::COMPONENT_WORDS[$component],
                    Money::format($computed),
                    Money::format($recorded),
                    Money::format($recorded - $computed),
                ),
                userId: $user->id,
            );

            return $adjustment;
        });
    }

    public function removeAdjustment(ExistingLoanRegistration $registration, ExistingLoanAdjustment $adjustment, User $user): void
    {
        $this->assertEditable($registration);

        DB::transaction(function () use ($registration, $adjustment, $user): void {
            $registration = $this->lockedDraft($registration->id);
            $adjustment = ExistingLoanAdjustment::query()
                ->where('registration_id', $registration->id)
                ->whereKey($adjustment->id)
                ->lockForUpdate()
                ->first() ?? throw self::conflict(self::NO_LONGER_A_DRAFT, self::CODE_NOT_A_DRAFT);

            AuditLogService::log(
                action: 'existing_loan_adjustment_removed',
                auditable: $registration,
                oldValues: ['component' => $adjustment->component, 'recorded' => $adjustment->recorded, 'difference' => $adjustment->difference],
                description: sprintf('Existing loan draft #%d: %s adjustment removed', $registration->id, ExistingLoanAdjustment::COMPONENT_WORDS[$adjustment->component]),
                userId: $user->id,
            );

            $adjustment->delete();
            $registration->fill(['confirmed_figures' => null, 'recorded_figures' => null, 'updated_by' => $user->id])->save();
        });
    }

    public function discard(ExistingLoanRegistration $registration, User $user): void
    {
        $this->assertEditable($registration);

        DB::transaction(function () use ($registration, $user): void {
            $registration = $this->lockedDraft($registration->id);
            $registration->fill([
                'status' => ExistingLoanRegistration::STATUS_DISCARDED,
                'discarded_at' => Carbon::now(),
                'updated_by' => $user->id,
            ])->save();

            AuditLogService::log(
                action: 'existing_loan_draft_discarded',
                auditable: $registration,
                description: "Existing loan draft #{$registration->id} discarded",
                userId: $user->id,
            );
        });
    }

    /**
     * Confirm & Save (plan §5, step 7). The member's and branch's locks, then
     * one transaction: the registration row first (so two confirms of one
     * draft queue on it), the member row, a fresh plan and replay held to the
     * confirmed figures, then the writes. A failure writes nothing.
     *
     * @return array{loan: Loan, replayed: bool} the registered loan, and
     *                                           whether it was registered earlier under this key (a repeat,
     *                                           including one that waited on the first save's lock)
     *
     * @throws ValidationException|HttpResponseException
     */
    public function register(ExistingLoanRegistration $registration, string $idempotencyKey, ?bool $inOpeningBalances, User $user, bool $confirmDuplicate = false): array
    {
        if ($registration->status === ExistingLoanRegistration::STATUS_DISCARDED) {
            throw ValidationException::withMessages(['status' => [self::DISCARDED]]);
        }

        if ($registration->confirmed_figures === null && $registration->isDraft()) {
            throw ValidationException::withMessages(['recorded' => [self::NOT_RECONCILED]]);
        }

        $memberId = (int) $registration->borrower_id;
        $branchId = (int) $registration->branch_id;
        // Read before the transaction, to be locked as its first statement;
        // checked again under the draft's lock.
        $collateralIds = RegistrationSecurity::ids($registration->payload['details']['collateral_ids'] ?? []);

        try {
            return MemberLock::whileHeld($memberId, function () use ($registration, $idempotencyKey, $inOpeningBalances, $user, $memberId, $branchId, $collateralIds, $confirmDuplicate): array {
                try {
                    return $this->branches->whileTakingNew($branchId, BranchWriteGuard::LOANS, fn (): array => RegistrationTransaction::run(
                        fn (): array => $this->registerLocked($registration->id, $idempotencyKey, $inOpeningBalances, $user, $memberId, $branchId, $collateralIds, $confirmDuplicate),
                    ));
                } catch (ValidationException $refused) {
                    $errors = $refused->errors();

                    if (isset($errors['branch'])) {
                        throw ValidationException::withMessages(['borrower_id' => $errors['branch']]);
                    }

                    throw $refused;
                }
            });
        } catch (HttpException $busy) {
            // The member's or the branch's lock wait ran out (MemberLock,
            // BranchWriteGuard): the same words, with the wizard's code.
            if ($busy->getStatusCode() === 409) {
                throw self::conflict($busy->getMessage(), self::CODE_BUSY);
            }

            throw $busy;
        }
    }

    /**
     * A wizard 409: the sentence the user reads, and the `code` the screen
     * acts on (the CODE_ constants), in the shape of the app's other coded
     * answers (`{message, code}`). Nothing is written.
     */
    public static function conflict(string $message, string $code): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => $message, 'code' => $code], 409));
    }

    /**
     * The lock order of every pledge write (CollateralAttacher): the
     * collateral rows first, in id order, as the transaction's first
     * statement, so CollateralPledgeGuard reads a snapshot taken after them;
     * then the draft, the member, and the loan rows the new loan's numbering
     * reads.
     *
     * @param  list<int>  $collateralIds  the draft's collateral, read before the transaction
     * @return array{loan: Loan, replayed: bool}
     */
    private function registerLocked(int $registrationId, string $key, ?bool $inOpeningBalances, User $user, int $memberId, int $branchId, array $collateralIds, bool $confirmDuplicate): array
    {
        $collaterals = CollateralAttacher::lock($collateralIds);
        $registration = ExistingLoanRegistration::query()->whereKey($registrationId)->lockForUpdate()->firstOrFail();

        if ($registration->status === ExistingLoanRegistration::STATUS_REGISTERED) {
            if (! hash_equals((string) $registration->idempotency_key, $key)) {
                throw self::conflict(self::alreadyRegistered($registration), self::CODE_ALREADY_REGISTERED);
            }

            // The key's body: a repeat must give the same answer.
            if ($registration->in_opening_balances !== $inOpeningBalances) {
                throw ValidationException::withMessages(['idempotency_key' => [self::KEY_OTHER_ANSWER]]);
            }

            return ['loan' => Loan::query()->findOrFail($registration->loan_id), 'replayed' => true];
        }

        $lockedIds = RegistrationSecurity::ids($registration->payload['details']['collateral_ids'] ?? []);

        if (! $registration->isDraft() || $registration->confirmed_figures === null
            || array_diff($lockedIds, $collateralIds) !== [] || array_diff($collateralIds, $lockedIds) !== []) {
            throw self::conflict(self::CHANGED_WHILE_SAVING, self::CODE_CHANGED_WHILE_SAVING);
        }

        // Locked on the unique index, so two drafts confirmed with one key
        // queue here (or deadlock, which answers 409), never a 500.
        $keyTaken = ExistingLoanRegistration::query()
            ->where('idempotency_key', $key)
            ->whereKeyNot($registration->id)
            ->lockForUpdate()
            ->exists();

        if ($keyTaken) {
            throw ValidationException::withMessages(['idempotency_key' => [self::KEY_USED_ELSEWHERE]]);
        }

        $member = Borrower::query()->whereKey($memberId)->lockForUpdate()
            ->first(['id', 'first_name', 'middle_name', 'last_name', 'suffix', 'borrower_code', 'status', 'branch_id']);

        if ($member === null || $member->status !== 'active' || (int) $member->branch_id !== $branchId || (int) $registration->borrower_id !== $memberId) {
            throw self::conflict(self::MEMBER_CHANGED, self::CODE_MEMBER_CHANGED);
        }

        $plan = $this->planner->plan($registration, $user, writing: true);
        // Again under the member's lock: a likely duplicate saved since step 2
        // asks again, unless step 2 confirmed that same loan (review M1b).
        $duplicates = $this->confirmedDuplicates($memberId, $plan->details, $confirmDuplicate);
        $openingRefusal = $this->openingPosition->refusal($inOpeningBalances, $plan->releaseDate());

        if ($openingRefusal !== null) {
            throw ValidationException::withMessages(['in_opening_balances' => [$openingRefusal]]);
        }

        $replay = $this->replay->run($plan, $registration->id, $user, $this->adjustmentsOf($registration));

        if ($replay['loan']['status'] === 'completed' || $replay['figures']['total_outstanding'] === '0.00') {
            throw ValidationException::withMessages(['payments' => [self::FULLY_PAID]]);
        }

        if (! self::sameDeductions($plan, (array) $registration->confirmed_figures)) {
            throw self::conflict(self::DEDUCTIONS_CHANGED, self::CODE_FEES_CHANGED);
        }

        if (! self::sameFigures($replay['figures'], (array) $registration->confirmed_figures)) {
            throw self::conflict(self::BALANCES_CHANGED, self::CODE_BALANCES_CHANGED);
        }

        $now = Carbon::now();
        // The commit point (CRM task LLMP-1, D3): every refusal above is
        // behind, so only a registration that commits uses its EXST- number.
        // A refusal below rolls it back with everything else.
        $number = $this->numbers->assign();
        $loan = AuditLogService::withoutModelAuditing(fn (): Loan => $this->writer->write($plan, $registration->id, $user->id, $now, $number));

        // The replay's periods, exactly as the engine left them.
        foreach ($replay['periods'] as $period) {
            DB::table('amortization_schedules')
                ->where('loan_id', $loan->id)
                ->where('period_number', $period['period_number'])
                ->update($period);
        }

        $loan->forceFill(['insurance_remaining_balance' => $replay['loan']['insurance_remaining_balance']])->saveQuietly();

        $this->writeHistory($loan, $registration, $plan, $replay['payments'], $now);

        // Step 2's co-makers and collateral, by the loan form's writes. The
        // registered loan is ongoing, so from here they are as fixed as a
        // released loan's.
        $this->security->link($loan, $plan->coMakerIds(), $user);
        $this->security->pledge($loan, $collaterals, $plan->collateralIds(), $user);

        $loan->refresh();

        $journal = $this->openingPosition->posts($inOpeningBalances, $plan->releaseDate())
            ? $this->openingPosition->post($loan, (int) Money::toCentavos((string) $replay['figures']['outstanding_principal']), $plan->releaseDate(), $user)
            : null;

        $this->billing->registered($loan, BillableEvents::CHANNEL_WIZARD);

        $registration->fill([
            'status' => ExistingLoanRegistration::STATUS_REGISTERED,
            'loan_id' => $loan->id,
            'idempotency_key' => $key,
            'registered_at' => $now,
            'in_opening_balances' => $inOpeningBalances,
            'original_schedule' => $plan->engineRows,
            'updated_by' => $user->id,
        ])->save();

        $this->audit($loan, $member, $plan, $replay['figures'], $journal !== null, $user, $now, $duplicates);

        // The registered loan opens exactly at the confirmed position (§3.4).
        if (! self::sameFigures($this->replay->figures($loan), (array) $registration->confirmed_figures)) {
            throw self::conflict(self::BALANCES_CHANGED, self::CODE_BALANCES_CHANGED);
        }

        return ['loan' => $loan, 'replayed' => false];
    }

    /**
     * Step 2's likely-duplicate check: the ids of the member's existing or
     * imported loans released that day for that amount, stored with the
     * details once "Save anyway" was chosen (empty when there are none);
     * otherwise the 422 asking to confirm (PossibleDuplicateLoan).
     *
     * @param  array<string, mixed>  $details  details() as stored
     * @return list<int>
     *
     * @throws HttpResponseException
     */
    private function checkDuplicate(?int $memberId, array $details, bool $confirmed): array
    {
        if ($memberId === null) {
            return [];
        }

        $principal = (int) Money::toCentavos((string) $details['principal_amount']);
        $matches = PossibleDuplicateLoan::find($memberId, (string) $details['date_released'], $principal);

        if ($matches->isNotEmpty() && ! $confirmed) {
            throw PossibleDuplicateLoan::refusal($matches, (string) $details['date_released'], $principal);
        }

        return $matches->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Confirm & Save's likely-duplicate check, under the member's lock: the
     * matching loans, when the save goes ahead; the 422 when this request
     * didn't confirm and any match wasn't confirmed at step 2 (a loan saved
     * since asks again, review L3).
     *
     * @param  array<string, mixed>  $details
     * @return Collection<int, Loan>
     *
     * @throws HttpResponseException
     */
    private function confirmedDuplicates(int $memberId, array $details, bool $confirmed): Collection
    {
        $principal = (int) Money::toCentavos((string) $details['principal_amount']);
        $matches = PossibleDuplicateLoan::find($memberId, (string) $details['date_released'], $principal);
        $confirmedAtStep2 = array_map('intval', (array) ($details[self::DUPLICATE_CONFIRMED] ?? []));

        if (! $confirmed && $matches->contains(fn (Loan $match): bool => ! in_array((int) $match->id, $confirmedAtStep2, true))) {
            throw PossibleDuplicateLoan::refusal($matches, (string) $details['date_released'], $principal);
        }

        return $matches;
    }

    /**
     * The draft re-read under its row lock, inside the caller's transaction:
     * a draft registered or discarded since it was read answers 409.
     *
     * @throws HttpResponseException
     */
    private function lockedDraft(int $registrationId): ExistingLoanRegistration
    {
        $registration = ExistingLoanRegistration::query()->whereKey($registrationId)->lockForUpdate()->first();

        if ($registration === null || ! $registration->isDraft()) {
            throw self::conflict(self::NO_LONGER_A_DRAFT, self::CODE_NOT_A_DRAFT);
        }

        return $registration;
    }

    public static function alreadyRegistered(ExistingLoanRegistration $registration): string
    {
        $number = Loan::query()->whereKey($registration->loan_id)->first(Loan::DISPLAY_NUMBER_COLUMNS)?->displayNumber();

        return "This draft was already registered as loan {$number}.";
    }

    /** A preview of a registered draft: "This draft is already registered as OLD-0001." */
    public static function registeredAs(ExistingLoanRegistration $registration): string
    {
        $number = Loan::query()->whereKey($registration->loan_id)->first(Loan::DISPLAY_NUMBER_COLUMNS)?->displayNumber();

        return "This draft is already registered as {$number}.";
    }

    /**
     * Step 6: compare the replay with the record, per component. Every
     * difference must be ₱0.00 once the documented adjustments are applied;
     * then the replay's figures become the confirmed opening position.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException|HttpResponseException
     */
    private function reconcile(ExistingLoanRegistration $registration, array $input, User $user): void
    {
        $validated = RegistrationSteps::validate('reconciliation', $input, $user);
        ['plan' => $plan, 'replay' => $replay] = $this->replay($registration, $user);
        $figures = $replay['figures'];

        if ($replay['loan']['status'] === 'completed' || $figures['total_outstanding'] === '0.00') {
            throw ValidationException::withMessages(['payments' => [self::FULLY_PAID]]);
        }

        $errors = [];
        $names = [];

        foreach (RegistrationReplay::COMPONENT_FIGURES as $component => $key) {
            $computed = self::signedCentavos((string) $figures[$key]);
            $recorded = (int) Money::toCentavos((string) $validated['recorded'][$component]);

            if ($computed !== $recorded) {
                $words = ExistingLoanAdjustment::COMPONENT_WORDS[$component];
                $names[] = $words;
                $errors["recorded.{$component}"] = [sprintf(
                    '%s: Lendy works out %s, your record shows %s (a difference of %s). Correct the payments or schedule, or add a documented adjustment.',
                    $words,
                    Money::format($computed),
                    Money::format($recorded),
                    Money::format($recorded - $computed),
                )];
            }
        }

        if ($errors !== []) {
            DB::transaction(function () use ($registration): void {
                $this->lockedDraft($registration->id)->fill(['confirmed_figures' => null, 'recorded_figures' => null])->save();
            });

            throw new HttpResponseException(response()->json([
                'message' => 'These balances don\'t match your record: '.implode(', ', $names).'.',
                'errors' => $errors,
            ], 422));
        }

        DB::transaction(function () use ($registration, $validated, $figures, $plan, $user): void {
            $registration = $this->lockedDraft($registration->id);
            $registration->fill([
                'recorded_figures' => array_map(
                    static fn (string $value): string => ImportedLoanWriter::pesos((int) Money::toCentavos($value)),
                    array_map('strval', $validated['recorded']),
                ),
                // With the fees deducted, so a catalog amount that moves
                // before Confirm is caught, never recorded silently.
                'confirmed_figures' => [...$figures, 'total_deductions' => ImportedLoanWriter::pesos($plan->deductedCentavos())],
                'updated_by' => $user->id,
            ])->save();

            AuditLogService::log(
                action: 'existing_loan_draft_step_saved',
                auditable: $registration,
                description: sprintf('Existing loan draft #%d: Reconciliation saved; balances match the record', $registration->id),
                userId: $user->id,
            );
        });
    }

    /**
     * Step 2's fields as stored: trimmed, money as two-decimal strings, the
     * rate exactly as sent. A previous loan no. is optional (blank is null);
     * one already on file is refused here.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function details(array $validated, User $user): array
    {
        $loanNo = trim((string) ($validated['external_loan_no'] ?? ''));
        LoanNumberDuplicates::refuse($loanNo, $user);

        $purpose = isset($validated['purpose']) ? trim((string) $validated['purpose']) : '';
        $firstPayment = $validated['first_payment_date'] ?? null;

        return [
            'external_loan_no' => $loanNo === '' ? null : $loanNo,
            'loan_product_id' => (int) $validated['loan_product_id'],
            'principal_amount' => ImportedLoanWriter::pesos((int) Money::toCentavos((string) $validated['principal_amount'])),
            'interest_rate' => trim((string) $validated['interest_rate']),
            'term' => (int) $validated['term'],
            'frequency' => (string) $validated['frequency'],
            'date_released' => (string) $validated['date_released'],
            'as_of_date' => (string) $validated['as_of_date'],
            'purpose' => $purpose === '' ? null : $purpose,
            'account_officer_id' => isset($validated['account_officer_id']) ? (int) $validated['account_officer_id'] : null,
            'scb_amount' => ImportedLoanWriter::pesos((int) (Money::toCentavos((string) ($validated['scb_amount'] ?? '0')) ?? 0)),
            'first_payment_date' => $firstPayment === null ? null : (string) $firstPayment,
            'co_maker_ids' => RegistrationSecurity::ids($validated['co_maker_ids'] ?? []),
            'collateral_ids' => RegistrationSecurity::ids($validated['collateral_ids'] ?? []),
        ];
    }

    /**
     * Step 2's account officer, co-makers and collateral, against the member
     * the draft holds and the saving user's permissions and branches.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws ValidationException
     */
    private function checkSecurity(ExistingLoanRegistration $registration, array $details, User $user): void
    {
        $chosen = ($details['account_officer_id'] ?? null) !== null || $details['co_maker_ids'] !== [] || $details['collateral_ids'] !== [];

        if (! $chosen) {
            return;
        }

        if ($registration->borrower_id === null || $registration->branch_id === null) {
            throw ValidationException::withMessages(['step' => [self::MEMBER_FIRST]]);
        }

        $this->security->check($details, (int) $registration->borrower_id, (int) $registration->branch_id, $user);
    }

    /**
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $current
     */
    private function scheduleChanged(array $previous, array $current): bool
    {
        foreach (self::SCHEDULE_FIELDS as $field) {
            if ((string) ($previous[$field] ?? '') !== (string) ($current[$field] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $details
     * @return list<array<string, string>>
     *
     * @throws ValidationException
     */
    private function fees(array $items, ?array $details): array
    {
        $errors = [];
        $deducted = 0;
        $stored = [];
        $items = array_values($items);
        $catalog = $this->catalogFor($items, $details);

        foreach ($items as $i => $item) {
            if (isset($item['fee_id'])) {
                $fee = $catalog[(int) $item['fee_id']] ?? null;

                if ($fee === null) {
                    $errors["items.{$i}.fee_id"] = [RegistrationCatalogFees::NOT_APPLICABLE];

                    continue;
                }

                // The server's name, type and amount; a sent amount is ignored.
                $item = ['fee_id' => $fee['fee_id'], 'name' => $fee['name'], 'type' => $fee['type'], 'amount' => ImportedLoanWriter::pesos($fee['amount']), 'status' => $item['status']];
            }

            $centavos = (int) Money::toCentavos((string) $item['amount']);

            if ($item['status'] === 'unpaid' && $item['type'] !== 'insurance_premium') {
                $errors["items.{$i}.status"] = ['Only the insurance premium can be left unpaid. Record other fees as deducted from proceeds or paid separately, or adjust the balance on the Reconciliation step.'];
            }

            if ($item['status'] === 'deducted') {
                $deducted += $centavos;
            }

            $stored[] = [
                ...(isset($item['fee_id']) ? ['fee_id' => (int) $item['fee_id']] : []),
                'name' => trim((string) $item['name']),
                'type' => (string) $item['type'],
                'amount' => ImportedLoanWriter::pesos($centavos),
                'status' => (string) $item['status'],
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($details !== null) {
            RegistrationPlanner::assertFeesWithinPrincipal($deducted, (int) Money::toCentavos((string) $details['principal_amount']));
        }

        return $stored;
    }

    /**
     * The catalog fees step 2's terms make, when any item picks one.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $details
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException when no terms are saved yet
     */
    private function catalogFor(array $items, ?array $details): array
    {
        if (array_filter($items, static fn (array $item): bool => isset($item['fee_id'])) === []) {
            return [];
        }

        if ($details === null) {
            throw ValidationException::withMessages(['step' => [sprintf(RegistrationPlanner::MISSING_STEPS, RegistrationPlanner::STEP_WORDS['details'])]]);
        }

        $stub = $this->planner->stub($this->product($details), $details);
        $this->planner->engineRows($stub, $details);

        return $this->catalog->applicable($stub);
    }

    /**
     * Step 4's adjusted rows: the engine's periods, each due date after the
     * one before (the first after the release date), principal adding up to
     * the loan amount, interest as typed (plan §3.1).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    private function scheduleRows(ExistingLoanRegistration $registration, array $rows): array
    {
        $details = $registration->stepPayload('details');

        if ($details === null) {
            throw ValidationException::withMessages(['step' => [sprintf(RegistrationPlanner::MISSING_STEPS, RegistrationPlanner::STEP_WORDS['details'])]]);
        }

        $engine = $this->planner->engineRows($this->planner->stub($this->product($details), $details), $details);
        $rows = array_values($rows);

        if (count($rows) !== count($engine)) {
            throw ValidationException::withMessages(['rows' => [sprintf(
                'The schedule keeps its %d periods. To add or remove one, change the term on the Original Details step.',
                count($engine),
            )]]);
        }

        $errors = [];
        $previous = (string) $details['date_released'];
        $principal = 0;
        $stored = [];

        foreach ($rows as $i => $row) {
            if ((int) $row['period_number'] !== $i + 1) {
                $errors["rows.{$i}.period_number"] = [sprintf('Period %d must be numbered %d.', $i + 1, $i + 1)];
            }

            if ((string) $row['due_date'] <= $previous) {
                $errors["rows.{$i}.due_date"] = [$i === 0
                    ? 'The first due date must be after the original release date.'
                    : sprintf('Period %d\'s due date must be after period %d\'s.', $i + 1, $i)];
            }

            $previous = (string) $row['due_date'];
            $principalDue = (int) Money::toCentavos((string) $row['principal_due']);
            $principal += $principalDue;

            $stored[] = [
                'period_number' => $i + 1,
                'due_date' => (string) $row['due_date'],
                'principal_due' => ImportedLoanWriter::pesos($principalDue),
                'interest_due' => ImportedLoanWriter::pesos((int) Money::toCentavos((string) $row['interest_due'])),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $expected = (int) Money::toCentavos((string) $details['principal_amount']);

        if ($principal !== $expected) {
            throw ValidationException::withMessages(['rows' => [sprintf(
                'The principal column adds up to %s, but the loan amount is %s.',
                Money::format($principal),
                Money::format($expected),
            )]]);
        }

        return $stored;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $payload
     * @return array{payments: list<array<string, mixed>>, penalties: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function payments(array $validated, array $payload): array
    {
        $details = $payload['details'] ?? null;

        if ($details === null) {
            throw ValidationException::withMessages(['step' => [sprintf(RegistrationPlanner::MISSING_STEPS, RegistrationPlanner::STEP_WORDS['details'])]]);
        }

        $errors = [];
        $payments = [];

        foreach (array_values($validated['payments']) as $i => $payment) {
            $refusal = PaymentRules::dateRefusal((string) $payment['payment_date'], $details);

            if ($refusal !== null) {
                $errors["payments.{$i}.payment_date"] = [$refusal];
            }

            $reference = isset($payment['reference_number']) ? trim((string) $payment['reference_number']) : '';
            $remarks = isset($payment['remarks']) ? trim((string) $payment['remarks']) : '';

            $payments[] = [
                'payment_date' => (string) $payment['payment_date'],
                'amount' => ImportedLoanWriter::pesos((int) Money::toCentavos((string) $payment['amount'])),
                'method' => (string) $payment['method'],
                'reference_number' => $reference === '' ? null : $reference,
                'remarks' => $remarks === '' ? null : $remarks,
            ];
        }

        $dueDates = $this->dueDates($payload, $details);
        $penalties = [];

        foreach (array_values($validated['penalties']) as $i => $penalty) {
            $refusal = PaymentRules::penaltyRefusal((int) $penalty['period_number'], (string) $penalty['charged_on'], $dueDates, $details);

            if ($refusal !== null) {
                $errors[$refusal[0] === 'period' ? "penalties.{$i}.period_number" : "penalties.{$i}.charged_on"] = [$refusal[1]];
            }

            $remarks = isset($penalty['remarks']) ? trim((string) $penalty['remarks']) : '';

            $penalties[] = [
                'period_number' => (int) $penalty['period_number'],
                'charged_on' => (string) $penalty['charged_on'],
                'amount' => ImportedLoanWriter::pesos((int) Money::toCentavos((string) $penalty['amount'])),
                'remarks' => $remarks === '' ? null : $remarks,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['payments' => $payments, 'penalties' => $penalties];
    }

    /**
     * Each period's due date, by period number: the adjusted schedule's when
     * saved, else the engine's.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $details
     * @return array<int, string>
     */
    private function dueDates(array $payload, array $details): array
    {
        $rows = $payload['schedule']['rows'] ?? null;

        if (! is_array($rows)) {
            $rows = $this->planner->engineRows($this->planner->stub($this->product($details), $details), $details);
        }

        return array_column(array_map(static fn (array $row): array => [
            'period_number' => (int) $row['period_number'],
            'due_date' => (string) $row['due_date'],
        ], $rows), 'due_date', 'period_number');
    }

    /** @param  array<string, mixed>  $details */
    private function product(array $details): LoanProduct
    {
        return LoanProduct::query()->findOrFail((int) $details['loan_product_id']);
    }

    /**
     * A signed peso amount in exact centavos: the sign, then the amount
     * through Money::toCentavos (which refuses negatives). Never reads an
     * unusable amount as ₱0.00.
     */
    public static function signedCentavos(string $pesos): int
    {
        $pesos = trim($pesos);
        $negative = str_starts_with($pesos, '-');
        $centavos = Money::toCentavos($negative ? substr($pesos, 1) : $pesos);

        if ($centavos === null) {
            throw new \UnexpectedValueException('Not a peso amount.');
        }

        return $negative ? -$centavos : $centavos;
    }

    /**
     * The documented adjustments' differences, in centavos.
     *
     * @return list<array{component: string, difference: int}>
     */
    private function adjustmentsOf(ExistingLoanRegistration $registration): array
    {
        return ExistingLoanAdjustment::query()
            ->where('registration_id', $registration->id)
            ->orderBy('id')
            ->get(['component', 'difference'])
            ->map(static fn (ExistingLoanAdjustment $a): array => [
                'component' => $a->component,
                'difference' => self::signedCentavos((string) $a->difference),
            ])
            ->all();
    }

    /**
     * The past payments and penalties, as the replay allocated them.
     *
     * @param  list<array<string, mixed>>  $payments
     */
    private function writeHistory(Loan $loan, ExistingLoanRegistration $registration, RegistrationPlan $plan, array $payments, Carbon $now): void
    {
        $rows = array_map(static fn (array $payment): array => [
            'loan_id' => $loan->id,
            'registration_id' => $registration->id,
            'sequence' => $payment['sequence'],
            'payment_date' => $payment['payment_date'],
            'amount' => $payment['amount'],
            'method' => $payment['method'],
            'reference_number' => $payment['reference_number'],
            'remarks' => $payment['remarks'],
            'principal_applied' => $payment['principal_applied'],
            'interest_applied' => $payment['interest_applied'],
            'penalty_applied' => $payment['penalty_applied'],
            'insurance_applied' => $payment['insurance_applied'],
            'overpayment' => $payment['overpayment'],
            'allocations' => json_encode($payment['allocations'], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ], $payments);

        foreach (array_chunk($rows, 200) as $chunk) {
            HistoricalPayment::query()->insert($chunk);
        }

        $penalties = array_map(static fn (array $penalty): array => [
            'loan_id' => $loan->id,
            'registration_id' => $registration->id,
            'period_number' => $penalty['period_number'],
            'charged_on' => $penalty['charged_on'],
            'amount' => ImportedLoanWriter::pesos($penalty['amount']),
            'remarks' => $penalty['remarks'],
            'created_at' => $now,
        ], $plan->penalties);

        foreach (array_chunk($penalties, 200) as $chunk) {
            HistoricalPenaltyCharge::query()->insert($chunk);
        }
    }

    /**
     * The `existing_loan_registered` row, in words (plan §6.2): who
     * registered it and when it was entered, the original release date, the
     * figures (the loan amount, its deductions and net proceeds, and each
     * balance it opens with), and the counts of past payments, past
     * penalties, fees and adjustments.
     *
     * @param  array<string, string|null>  $figures
     */
    private function audit(Loan $loan, Borrower $member, RegistrationPlan $plan, array $figures, bool $posted, User $user, Carbon $now, Collection $duplicates): void
    {
        $count = static fn (int $n, string $one, string $many): string => number_format($n).' '.($n === 1 ? $one : $many);
        $pesos = static fn (?string $value): string => Money::format((int) Money::toCentavos((string) ($value ?? '0')));
        $adjustments = ExistingLoanAdjustment::query()->where('registration_id', $loan->registration_id)->count();
        $deducted = $plan->deductedCentavos();
        $registeredBy = trim((string) $user->full_name);

        AuditLogService::log(
            action: 'existing_loan_registered',
            auditable: $loan,
            newValues: [
                'loan_account_number' => $loan->loan_account_number,
                'external_loan_no' => $loan->external_loan_no,
                'registered_by' => $registeredBy,
                'registered_at' => $now->toDateTimeString(),
                'date_released' => $plan->releaseDate(),
                'principal_amount' => ImportedLoanWriter::pesos($plan->principalCentavos()),
                'total_deductions' => ImportedLoanWriter::pesos($deducted),
                'net_proceeds' => ImportedLoanWriter::pesos($plan->principalCentavos() - $deducted),
                'as_of_date' => $plan->asOf,
                'outstanding_principal' => $figures['outstanding_principal'],
                'outstanding_interest' => $figures['outstanding_interest'],
                'outstanding_penalty' => $figures['outstanding_penalty'],
                'insurance_owed' => $figures['insurance_owed'],
                'total_outstanding' => $figures['total_outstanding'],
                'past_payments' => count($plan->payments),
                'past_penalties' => count($plan->penalties),
                'fees' => count($plan->fees),
                'adjustments' => $adjustments,
                'co_makers' => count($plan->coMakerIds()),
                'collaterals' => count($plan->collateralIds()),
                'opening_position_posted' => $posted,
                ...PossibleDuplicateLoan::savedAnyway($duplicates)['values'],
            ],
            description: sprintf(
                'Existing loan %s%s registered for %s (%s) by %s, entered %s; originally released %s; Loan Amount %s, deductions %s, net proceeds %s; balances as of %s: Principal Balance %s, unpaid interest %s, unpaid penalty %s, insurance premium owed %s, Total Outstanding %s; %s, %s, %s, %s%s.',
                $loan->displayNumber(),
                $loan->external_loan_no === null ? '' : " (previous loan no. {$loan->external_loan_no})",
                $member->full_name,
                $member->borrower_code,
                $registeredBy,
                $now->format('M j, Y \\a\\t g:i A'),
                RegistrationPlanner::day($plan->releaseDate()),
                Money::format($plan->principalCentavos()),
                Money::format($deducted),
                Money::format($plan->principalCentavos() - $deducted),
                RegistrationPlanner::day($plan->asOf),
                $pesos($figures['outstanding_principal']),
                $pesos($figures['outstanding_interest']),
                $pesos($figures['outstanding_penalty']),
                $pesos($figures['insurance_owed']),
                $pesos($figures['total_outstanding']),
                $count(count($plan->payments), 'past payment', 'past payments'),
                $count(count($plan->penalties), 'past penalty', 'past penalties'),
                $count(count($plan->fees), 'fee', 'fees'),
                $count($adjustments, 'adjustment', 'adjustments'),
                PossibleDuplicateLoan::savedAnyway($duplicates)['words'],
            ),
            userId: $user->id,
        );
    }

    /**
     * Whether the fees deducted from proceeds are still those the balances
     * were confirmed with. Figures confirmed before the deductions were
     * recorded with them carry none, and are never refused for it.
     *
     * @param  array<string, mixed>  $confirmed
     */
    public static function sameDeductions(RegistrationPlan $plan, array $confirmed): bool
    {
        if (! array_key_exists('total_deductions', $confirmed)) {
            return true;
        }

        return $confirmed['total_deductions'] === ImportedLoanWriter::pesos($plan->deductedCentavos());
    }

    /**
     * @param  array<string, string|null>  $a
     * @param  array<string, mixed>  $b
     */
    private static function sameFigures(array $a, array $b): bool
    {
        foreach (RegistrationReplay::CONFIRMED_KEYS as $key) {
            if (($a[$key] ?? null) !== ($b[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** @throws ValidationException */
    private function assertEditable(ExistingLoanRegistration $registration): void
    {
        if ($registration->status === ExistingLoanRegistration::STATUS_DISCARDED) {
            throw new HttpResponseException(response()->json(['message' => self::DISCARDED, 'errors' => ['status' => [self::DISCARDED]]], 422));
        }

        if ($registration->status === ExistingLoanRegistration::STATUS_REGISTERED) {
            throw new HttpResponseException(response()->json(['message' => self::REGISTERED, 'errors' => ['status' => [self::REGISTERED]]], 422));
        }
    }
}
