<?php

namespace Tests\Feature\ExistingLoans\Registration;

use App\Models\AccountingJournal;
use App\Models\AmortizationSchedule;
use App\Models\AuditLog;
use App\Models\BillableEvent;
use App\Models\Borrower;
use App\Models\Branch;
use App\Models\Collateral;
use App\Models\ExistingLoanRegistration;
use App\Models\Fee;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\ExistingLoans\Registration\RegistrationRegistrar;
use App\Services\ExistingLoans\Registration\RegistrationTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use PDOException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * Wave 2, slice W2c: the wizard's completions (plan §5 steps 2 and 3, §3.1,
 * §3.6, §2.2, §6.2) and the Wave 1 re-review's three Lows.
 */
class RegistrationCompletionsTest extends TestCase
{
    use BuildsRegistrations;

    private const OFFICER_REFUSAL = 'Choose an active staff member who can create loans in this member\'s branch as the account officer.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    // ── Step 2: First Payment Date ──────────────────────────────────────────

    public function test_the_first_payment_date_is_the_first_due_date_and_later_ones_keep_its_day_capped_at_month_end(): void
    {
        $id = $this->draft(['date_released' => '2026-01-10', 'first_payment_date' => '2026-01-31']);

        $original = $this->preview($id)->assertOk()->json('data.schedule.original');

        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30',
                '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30', '2026-12-31'],
            array_column($original, 'due_date'),
        );
        // The engine's amounts are unchanged: only the dates move.
        $this->assertSame(['1000.00'], array_values(array_unique(array_column($original, 'principal_due'))));
        $this->assertSame(['360.00'], array_values(array_unique(array_column($original, 'interest_due'))));

        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $this->assertSame('2026-12-31', $loan->maturity_date->toDateString());
        $this->assertSame(
            array_column($original, 'due_date'),
            AmortizationSchedule::query()->where('loan_id', $loan->id)->orderBy('period_number')->pluck('due_date')
                ->map(fn ($date): string => $date->toDateString())->all(),
        );
    }

    public function test_a_first_payment_date_outside_the_frequencys_window_is_refused_in_words(): void
    {
        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->step($id, 'details', $this->details(['first_payment_date' => '2026-01-15']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.first_payment_date.0', 'The first payment date must be after the original release date, Jan 15, 2026.');

        $this->step($id, 'details', $this->details(['first_payment_date' => '2026-03-16']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.first_payment_date.0', 'For a loan paid monthly, the first payment date can be at most 2 periods after the original release date: on or before Mar 15, 2026.');

        $this->step($id, 'details', $this->details(['first_payment_date' => '2026/02/15']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('first_payment_date');

        $this->step($id, 'details', $this->details(['first_payment_date' => '2026-03-15']))->assertOk();
    }

    public function test_an_upon_maturity_loans_first_payment_date_is_its_maturity_date(): void
    {
        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->step($id, 'details', $this->details(['frequency' => 'upon_maturity', 'term' => 3, 'first_payment_date' => '2026-04-20']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.first_payment_date.0', 'A loan paid upon maturity is paid once, on Apr 15, 2026. Leave the first payment date blank, or change the term.');

        $this->step($id, 'details', $this->details(['frequency' => 'upon_maturity', 'term' => 3, 'first_payment_date' => '2026-04-15']))->assertOk();
    }

    public function test_changing_the_first_payment_date_makes_the_schedule_again(): void
    {
        $id = $this->draft();

        $response = $this->step($id, 'details', $this->details(['first_payment_date' => '2026-02-20']))->assertOk();

        $this->assertSame('schedule_changed', $response->json('notices.0.code'));
        $this->assertSame('2026-02-20', $this->preview($id)->json('data.schedule.original.0.due_date'));
    }

    // ── Step 2: co-makers ───────────────────────────────────────────────────

    public function test_co_makers_follow_the_loan_forms_rules_and_are_linked_at_registration(): void
    {
        $withdrawn = Borrower::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => 'withdrawn',
            'membership_ended_on' => '2026-06-30',
        ]);
        $coMaker = Borrower::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->step($id, 'details', $this->details(['co_maker_ids' => [$withdrawn->id]]))
            ->assertUnprocessable()
            ->assertJsonFragment(['co_maker_ids.0' => ["{$withdrawn->full_name} ({$withdrawn->borrower_code}) has withdrawn: their membership ended on Jun 30, 2026, so they can't be a co-maker."]]);

        $this->step($id, 'details', $this->details(['co_maker_ids' => [$this->member->id]]))
            ->assertUnprocessable()
            ->assertJsonFragment(['co_maker_ids.0' => ['The member can\'t be a co-maker on their own loan.']]);

        $this->step($id, 'details', $this->details(['co_maker_ids' => [$coMaker->id]]))->assertOk();
        $this->step($id, 'fees', ['items' => []])->assertOk();
        $this->step($id, 'payments', ['payments' => $this->onTimePayments(10), 'penalties' => []])->assertOk();
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $linked = $loan->coMakers()->get();
        $this->assertCount(1, $linked);
        $this->assertSame($coMaker->id, (int) $linked[0]->member_borrower_id);
        $this->assertSame($this->admin->id, (int) $linked[0]->pivot->added_by);
    }

    public function test_a_co_maker_who_left_after_step_2_was_saved_is_refused_at_confirm_with_nothing_written(): void
    {
        $coMaker = Borrower::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);
        $id = $this->draft(['co_maker_ids' => [$coMaker->id]]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $coMaker->forceFill(['status' => 'deceased', 'membership_ended_on' => '2026-12-01'])->save();
        $loans = Loan::query()->count();

        $this->confirm($id)->assertUnprocessable()
            ->assertJsonFragment(['co_maker_ids.0' => ["{$coMaker->full_name} ({$coMaker->borrower_code}) is recorded as deceased: their membership ended on Dec 1, 2026, so they can't be a co-maker."]]);

        $this->assertSame($loans, Loan::query()->count());
    }

    public function test_co_makers_are_locked_after_registration_as_after_release(): void
    {
        $loan = $this->registered();

        $this->postJson("/api/loans/{$loan->id}/co-makers", [
            'first_name' => 'Late',
            'last_name' => 'Comaker',
            'relationship_to_borrower' => 'other',
        ])->assertUnprocessable();

        $this->assertSame(0, $loan->coMakers()->count());
    }

    // ── Step 2: collateral ──────────────────────────────────────────────────

    public function test_collateral_is_pledged_at_registration_with_the_attach_audit_row(): void
    {
        $collateral = Collateral::factory()->create(['borrower_id' => $this->member->id, 'amount' => '15000.00']);
        $loan = $this->registered(['collateral_ids' => [$collateral->id]]);

        $this->assertSame([$collateral->id], $loan->collaterals()->pluck('collaterals.id')->map(fn ($id): int => (int) $id)->all());
        $this->assertEquals(15000.0, (float) $loan->collaterals()->first()->pivot->snapshot_value);

        $row = AuditLog::query()->where('action', 'collateral_attached')->where('auditable_id', $loan->id)->sole();
        $this->assertSame(Loan::class, $row->auditable_type);
        $this->assertSame("Collateral #{$collateral->id} attached to loan EXST-00001 at ₱15,000.00", $row->description);
        $this->assertSame($this->admin->id, $row->user_id);
    }

    public function test_collateral_follows_the_loan_forms_rules(): void
    {
        $others = Collateral::factory()->create();
        $held = Collateral::factory()->create(['borrower_id' => $this->member->id]);
        $defaulted = Loan::factory()->create([
            'borrower_id' => $this->member->id,
            'branch_id' => $this->branch->id,
            'loan_product_id' => $this->product->id,
            'status' => 'defaulted',
            'loan_account_number' => 'LN-000777',
        ]);
        $defaulted->collaterals()->attach($held->id, ['snapshot_value' => '1000.00', 'attached_at' => now()]);

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->step($id, 'details', $this->details(['collateral_ids' => [$others->id]]))
            ->assertUnprocessable()
            ->assertJsonFragment(['collateral_ids.0' => ['This collateral is not registered to this loan\'s member.']]);

        // A defaulted loan counts as active for pledging.
        $this->step($id, 'details', $this->details(['collateral_ids' => [$held->id]]))
            ->assertUnprocessable()
            ->assertJsonFragment(['collateral_ids.0' => ['This collateral is already pledged to active loan LN-000777. Detach it there first.']]);

        $this->step($id, 'details', $this->details(['collateral_ids' => [$held->id, $held->id]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('collateral_ids.1');
    }

    public function test_a_collateral_pledged_elsewhere_after_step_2_is_refused_at_confirm_with_nothing_written(): void
    {
        $collateral = Collateral::factory()->create(['borrower_id' => $this->member->id]);
        $id = $this->draft(['collateral_ids' => [$collateral->id]]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $other = Loan::factory()->create([
            'borrower_id' => $this->member->id,
            'branch_id' => $this->branch->id,
            'loan_product_id' => $this->product->id,
            'status' => 'ongoing',
            'loan_account_number' => 'LN-000888',
        ]);
        $other->collaterals()->attach($collateral->id, ['snapshot_value' => '1000.00', 'attached_at' => now()]);

        $loans = Loan::query()->count();
        $events = BillableEvent::query()->count();

        $this->confirm($id)->assertUnprocessable()
            ->assertJsonFragment(['collateral_ids.0' => ['This collateral is already pledged to active loan LN-000888. Detach it there first.']]);

        $this->assertSame($loans, Loan::query()->count());
        $this->assertSame($events, BillableEvent::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'collateral_attached')->count());
        $this->assertSame('draft', ExistingLoanRegistration::query()->findOrFail($id)->status);
    }

    public function test_pledging_collateral_needs_the_collaterals_update_permission(): void
    {
        $collateral = Collateral::factory()->create(['borrower_id' => $this->member->id]);
        $clerk = $this->staffWith(['existing_loans:view', 'existing_loans:create', 'loans:create', 'borrowers:view'], [$this->branch->id]);
        $this->actingAs($clerk);

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->step($id, 'details', $this->details(['collateral_ids' => [$collateral->id]]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.collateral_ids.0', 'Pledging collateral needs the permission to update collaterals.');

        $this->step($id, 'details', $this->details(['collateral_ids' => []]))->assertOk();
    }

    // ── Step 2: account officer ─────────────────────────────────────────────

    public function test_the_account_officer_must_be_active_staff_who_can_create_loans_in_the_members_branch(): void
    {
        $other = Branch::factory()->create();
        $inactive = $this->staffWith(['loans:create'], [$this->branch->id]);
        $inactive->forceFill(['status' => 'inactive'])->save();
        $viewer = $this->staffWith(['loans:view'], [$this->branch->id]);
        $elsewhere = $this->staffWith(['loans:create'], [$other->id]);
        $officer = $this->staffWith(['loans:create'], [$this->branch->id]);

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();

        $this->assertNull($this->getJson("/api/existing-loans/registrations/{$id}")->json('data.account_officer'));

        foreach ([$inactive->id, $viewer->id, $elsewhere->id, 999999] as $refused) {
            $response = $this->step($id, 'details', $this->details(['account_officer_id' => $refused]))->assertUnprocessable();
            $this->assertSame([self::OFFICER_REFUSAL], $response->json('errors.account_officer_id'));
        }

        $saved = $this->step($id, 'details', $this->details(['account_officer_id' => $officer->id]))->assertOk();
        // Names only, as the AO staff list answers.
        $this->assertSame(['id' => $officer->id, 'name' => $officer->full_name], $saved->json('data.account_officer'));
        $this->assertSame(['id' => $officer->id, 'name' => $officer->full_name], $this->getJson("/api/existing-loans/registrations/{$id}")->json('data.account_officer'));
        $this->step($id, 'fees', ['items' => []])->assertOk();
        $this->step($id, 'payments', ['payments' => $this->onTimePayments(10), 'penalties' => []])->assertOk();
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));
        $this->assertSame($officer->id, $loan->account_officer_id);
    }

    public function test_an_account_officer_deactivated_after_step_2_is_refused_on_preview(): void
    {
        $officer = $this->staffWith(['loans:create'], [$this->branch->id]);
        $id = $this->draft(['account_officer_id' => $officer->id]);

        $officer->forceFill(['status' => 'inactive'])->save();

        $this->preview($id)->assertUnprocessable()->assertJsonPath('errors.account_officer_id.0', self::OFFICER_REFUSAL);
    }

    // ── Step 3: catalog fees ────────────────────────────────────────────────

    public function test_catalog_fees_are_worked_out_by_the_server_from_the_loans_own_figures(): void
    {
        $fixed = Fee::factory()->create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 250]);
        $percentage = Fee::factory()->create(['name' => 'Processing Fee', 'type' => 'percentage', 'value' => 1, 'applicable_product_ids' => [$this->product->id]]);
        $formula = Fee::factory()->create(['name' => 'Documentary Stamp Tax', 'type' => 'formula', 'value' => 0, 'formula_expression' => 'Principal Amount * 0.5%']);
        $elsewhere = Fee::factory()->create(['name' => 'Other Product Fee', 'type' => 'fixed', 'value' => 100, 'applicable_product_ids' => [LoanProduct::factory()->create()->id]]);

        $id = $this->draft(fees: [
            ['fee_id' => $fixed->id, 'status' => 'deducted'],
            // A sent amount is ignored: the server works it out.
            ['fee_id' => $percentage->id, 'status' => 'deducted', 'amount' => '1.00'],
            ['fee_id' => $formula->id, 'status' => 'paid_separately'],
            ['name' => 'Typed Notarial', 'type' => 'notarial_fee', 'amount' => '50.00', 'status' => 'deducted'],
        ]);

        $fees = $this->preview($id)->assertOk()->json('data.fees');
        $this->assertSame(
            [
                ['Credit Investigation Fee', 'other', '250.00', $fixed->id],
                ['Processing Fee', 'processing_fee', '120.00', $percentage->id],
                ['Documentary Stamp Tax', 'tax', '60.00', $formula->id],
                ['Typed Notarial', 'notarial_fee', '50.00', null],
            ],
            array_map(fn (array $item): array => [$item['name'], $item['type'], $item['amount'], $item['fee_id']], $fees['items']),
        );
        $this->assertSame('420.00', $fees['total_deductions']);
        $this->assertSame('11580.00', $fees['net_proceeds']);

        // The draft lists the fees that can be picked, with the server's amounts.
        $catalog = $this->getJson("/api/existing-loans/registrations/{$id}")->assertOk()->json('data.catalog_fees');
        $this->assertSame([$fixed->id, $percentage->id, $formula->id], array_column($catalog, 'fee_id'));
        $this->assertSame(['250.00', '120.00', '60.00'], array_column($catalog, 'amount'));

        // A change to the loan's figures works them out again.
        $this->step($id, 'details', $this->details(['principal_amount' => '10000.00']))->assertOk();
        $amounts = array_column($this->preview($id)->assertOk()->json('data.fees.items'), 'amount');
        $this->assertSame(['250.00', '100.00', '50.00', '50.00'], $amounts);

        $this->step($id, 'fees', ['items' => [['fee_id' => $elsewhere->id, 'status' => 'deducted']]])
            ->assertUnprocessable()
            ->assertJsonFragment(['items.0.fee_id' => ['This fee from Settings → Fees doesn\'t apply to this loan\'s product or terms.']]);
    }

    public function test_a_catalog_fee_needs_the_original_details_first(): void
    {
        $fee = Fee::factory()->create(['type' => 'fixed', 'value' => 250]);
        $id = $this->startDraft();

        $this->step($id, 'fees', ['items' => [['fee_id' => $fee->id, 'status' => 'deducted']]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.step.0', 'Fill in the Original Details step first.');
    }

    public function test_a_catalog_fee_posts_nothing_and_lands_in_the_loans_deductions(): void
    {
        $fee = Fee::factory()->create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 250]);
        $id = $this->draft(fees: [['fee_id' => $fee->id, 'status' => 'deducted']]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        $this->assertSame('250.00', (string) $loan->total_deductions);
        $this->assertSame('11750.00', (string) $loan->net_proceeds);
        $this->assertSame(0, AccountingJournal::query()->count());
    }

    // ── The Wave 1 re-review's Lows ─────────────────────────────────────────

    public function test_a_deadlock_while_saving_says_another_registration_was_being_saved(): void
    {
        $deadlock = new QueryException('mysql', 'select 1', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));

        try {
            RegistrationTransaction::run(fn () => throw $deadlock);
            $this->fail('A deadlock must answer 409.');
        } catch (HttpResponseException $conflict) {
            $this->assertSame(409, $conflict->getResponse()->getStatusCode());
            $this->assertSame(RegistrationRegistrar::BUSY, $conflict->getResponse()->getData(true)['message']);
            $this->assertSame('Another registration was being saved at that moment. Save again.', RegistrationRegistrar::BUSY);
        }

        $raced = new UniqueConstraintViolationException('mysql', 'insert', [], new PDOException('Duplicate entry'));
        $raced->index = 'loans_external_loan_no_unique';

        try {
            RegistrationTransaction::run(fn () => throw $raced);
            $this->fail('A raced Loan No. must answer 409.');
        } catch (HttpResponseException $conflict) {
            $this->assertSame(409, $conflict->getResponse()->getStatusCode());
            $this->assertSame(RegistrationRegistrar::CONFLICT, $conflict->getResponse()->getData(true)['message']);
        }
    }

    public function test_two_step_saves_of_one_draft_at_the_same_moment_keep_both_steps(): void
    {
        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();
        $this->step($id, 'details', $this->details())->assertOk();

        // Read before the other save landed, as a request in flight would.
        $stale = ExistingLoanRegistration::query()->findOrFail($id);

        $this->step($id, 'fees', ['items' => [['name' => 'Typed Fee', 'type' => 'other', 'amount' => '75.00', 'status' => 'deducted']]])->assertOk();

        app(RegistrationRegistrar::class)->saveStep($stale, 'payments', ['payments' => $this->onTimePayments(2), 'penalties' => []], $this->admin);

        $payload = ExistingLoanRegistration::query()->findOrFail($id)->payload;
        $this->assertSame('Typed Fee', $payload['fees']['items'][0]['name']);
        $this->assertCount(2, $payload['payments']['payments']);
    }

    public function test_previewing_a_registered_draft_answers_409_naming_its_loan(): void
    {
        $loan = $this->registered();

        $this->preview($loan->registration_id)->assertConflict()
            ->assertJsonPath('message', 'This draft is already registered as EXST-00001.');
    }

    // ── The `existing_loan_registered` audit row (plan §6.2) ────────────────

    public function test_the_registration_audit_row_names_who_when_the_figures_and_the_counts_in_words(): void
    {
        $fee = Fee::factory()->create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 250]);
        $id = $this->draft(fees: [['fee_id' => $fee->id, 'status' => 'deducted']]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $loan = Loan::query()->findOrFail($this->confirm($id)->assertCreated()->json('data.id'));

        /** @var User $admin */
        $admin = $this->admin;
        $row = AuditLog::query()->where('action', 'existing_loan_registered')->sole();

        $this->assertSame($loan->id, $row->auditable_id);
        $this->assertSame($admin->id, $row->user_id);
        $this->assertSame(
            'Existing loan EXST-00001 (previous loan no. OLD-0001) registered for '.$this->member->full_name.' ('.$this->member->borrower_code.') by '.$admin->full_name.', entered Dec 9, 2026 at 10:00 AM; originally released Jan 15, 2026; Loan Amount ₱12,000.00, deductions ₱250.00, net proceeds ₱11,750.00; balances as of Dec 9, 2026: Principal Balance ₱2,000.00, unpaid interest ₱720.00, unpaid penalty ₱0.00, insurance premium owed ₱0.00, Total Outstanding ₱2,720.00; 10 past payments, 0 past penalties, 1 fee, 0 adjustments.',
            $row->description,
        );
        $this->assertSame($admin->full_name, $row->new_values['registered_by']);
        $this->assertSame('2026-12-09 10:00:00', $row->new_values['registered_at']);
        $this->assertSame('2026-01-15', $row->new_values['date_released']);
        $this->assertSame('720.00', $row->new_values['outstanding_interest']);
        $this->assertSame(1, $row->new_values['fees']);
    }
}
