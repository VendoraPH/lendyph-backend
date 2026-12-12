<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\Loan;
use App\Services\ExistingLoans\PossibleDuplicateLoan;
use App\Services\ExistingLoans\Registration\RegistrationPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * CRM task LLMP-1 review: with the previous loan no. optional, the quick
 * entry takes an Idempotency-Key as POST /loans does (M1a), and both forms
 * ask to confirm a likely duplicate (M1b): the same member's existing or
 * imported loan released the same day for the same amount. A confirmed save
 * says so in its audit row.
 */
class ExistingLoanSaveGuardsTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_a_resend_with_the_same_key_returns_the_first_loan_and_saves_nothing(): void
    {
        $key = (string) Str::uuid();

        $first = $this->saveKeyed($key)->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $again = $this->saveKeyed($key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json(), $again->json());
        $this->assertSame('EXST-00001', $again->json('data.loan_account_number'));
        $this->assertSame(1, Loan::query()->where('external_loan_no', 'MCC-0001')->count());
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));
        $this->assertSame(1, AuditLog::query()->where('action', 'existing_loan_added')->count());
    }

    public function test_the_same_key_with_another_body_or_a_bad_key_is_refused(): void
    {
        $key = (string) Str::uuid();
        $this->saveKeyed($key)->assertCreated();

        $this->saveKeyed($key, ['external_loan_no' => 'MCC-0002', 'principal_amount' => '20000.00', 'principal_balance' => '1000.00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->saveKeyed('not-a-uuid', ['external_loan_no' => 'MCC-0003'])
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        $this->assertSame(1, Loan::query()->whereNotNull('loan_account_number')->count());
    }

    public function test_a_refused_save_keeps_no_key_so_it_can_be_sent_again(): void
    {
        $key = (string) Str::uuid();

        $this->saveKeyed($key, ['principal_balance' => '0.00', 'interest_balance' => '0.00'])->assertUnprocessable();
        $this->assertSame(0, DB::table('savings_idempotency_keys')->count());

        $this->saveKeyed($key)->assertCreated()->assertHeaderMissing('Idempotent-Replayed')->assertJsonPath('data.loan_account_number', 'EXST-00001');
    }

    public function test_without_a_key_nothing_changes(): void
    {
        $this->saveEntry()->assertCreated();
        $this->assertSame(0, DB::table('savings_idempotency_keys')->count());
    }

    public function test_the_quick_entry_asks_to_confirm_a_likely_duplicate(): void
    {
        $this->saveEntry()->assertCreated();

        $sentence = 'This member already has loan EXST-00001, released Jan 15, 2026 for ₱10,000.00. Check that this is a different loan, or save anyway.';

        $this->previewEntry(['external_loan_no' => null, 'confirm_duplicate' => false])->assertOk()
            ->assertJsonPath('data.possible_duplicate', ['code' => 'possible_duplicate', 'display_number' => 'EXST-00001', 'display_numbers' => ['EXST-00001'], 'message' => $sentence])
            ->assertJsonFragment(['field' => 'possible_duplicate', 'message' => $sentence]);

        $this->saveEntry(['external_loan_no' => null, 'confirm_duplicate' => false])->assertUnprocessable()->assertExactJson([
            'message' => $sentence,
            'code' => 'possible_duplicate',
            'errors' => ['possible_duplicate' => [$sentence]],
            'duplicate_of' => ['display_number' => 'EXST-00001', 'display_numbers' => ['EXST-00001']],
        ]);
        $this->assertSame(1, Loan::query()->count() - Loan::query()->whereNull('loan_account_number')->count());
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));

        $this->saveEntry(['external_loan_no' => null, 'confirm_duplicate' => true])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00002');

        $row = AuditLog::query()->where('action', 'existing_loan_added')->latest('id')->firstOrFail();
        $this->assertSame('EXST-00001', $row->new_values['saved_beside_possible_duplicate']);
        $this->assertStringEndsWith('; saved anyway beside possible duplicate EXST-00001 (same member, date released and amount)', $row->description);

        // Another date is no duplicate.
        $this->saveEntry(['external_loan_no' => 'MCC-0009', 'date_released' => '2026-01-16', 'confirm_duplicate' => false])->assertCreated();
    }

    public function test_a_voided_loan_is_no_duplicate(): void
    {
        $this->saveEntry()->assertCreated();
        Loan::query()->where('loan_account_number', 'EXST-00001')->update(['status' => 'void']);

        $this->saveEntry(['external_loan_no' => 'MCC-0002', 'confirm_duplicate' => false])->assertCreated();
    }

    public function test_the_wizard_asks_at_step_2_and_again_at_confirm(): void
    {
        $this->registered();

        // Step 2: the same member, release date and amount.
        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();
        $this->step($id, 'details', $this->details(['external_loan_no' => null, 'confirm_duplicate' => false]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'possible_duplicate')
            ->assertJsonPath('duplicate_of.display_number', 'EXST-00001');

        // Confirmed at step 2 for that loan: Confirm & Save goes ahead.
        $this->step($id, 'details', $this->details(['external_loan_no' => null, 'confirm_duplicate' => true]))->assertOk();
        $this->step($id, 'fees', ['items' => []])->assertOk();
        $this->step($id, 'payments', ['payments' => $this->onTimePayments(10), 'penalties' => []])->assertOk();
        $this->reconcile($id, $this->matchingRecord())->assertOk();
        $this->confirm($id)->assertCreated()->assertJsonPath('data.display_number', 'EXST-00002');

        $row = AuditLog::query()->where('action', 'existing_loan_registered')->latest('id')->firstOrFail();
        $this->assertSame('EXST-00001', $row->new_values['saved_beside_possible_duplicate']);
        $this->assertStringContainsString('saved anyway beside possible duplicate EXST-00001', $row->description);
    }

    public function test_a_duplicate_saved_after_step_2_asks_again_at_confirm(): void
    {
        $id = $this->draft(['external_loan_no' => null, 'confirm_duplicate' => false]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        $this->registered(['external_loan_no' => 'OLD-0009']);

        $this->confirm($id)->assertUnprocessable()->assertJsonPath('code', 'possible_duplicate')->assertJsonPath('duplicate_of.display_number', 'EXST-00001');
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));

        $this->confirm($id, body: ['confirm_duplicate' => true])->assertCreated()->assertJsonPath('data.display_number', 'EXST-00002');
    }

    public function test_another_member_another_amount_or_a_released_application_is_no_duplicate(): void
    {
        $this->saveEntry()->assertCreated();
        $first = Loan::query()->where('loan_account_number', 'EXST-00001')->firstOrFail();

        // Another member's loan with the same date and amount.
        $first->forceFill(['borrower_id' => Borrower::factory()->create(['branch_id' => $this->branch->id])->id])->saveQuietly();
        $this->previewEntry(['external_loan_no' => 'MCC-0002'])->assertOk()->assertJsonPath('data.possible_duplicate', null);

        // This member's, ₱0.01 off.
        $first->forceFill(['borrower_id' => $this->member->id, 'principal_amount' => '10000.01'])->saveQuietly();
        $this->previewEntry(['external_loan_no' => 'MCC-0002'])->assertOk()->assertJsonPath('data.possible_duplicate', null);

        // A loan released through a New Application: never an existing loan.
        $first->forceFill(['principal_amount' => '9999.00'])->saveQuietly();
        $released = $this->createReleasedLoan();
        $released->forceFill(['borrower_id' => $this->member->id, 'start_date' => '2026-01-15', 'principal_amount' => '10000.00'])->saveQuietly();
        $this->previewEntry(['external_loan_no' => 'MCC-0002'])->assertOk()->assertJsonPath('data.possible_duplicate', null);
        $this->saveEntry(['external_loan_no' => 'MCC-0002'])->assertCreated();
    }

    public function test_a_data_import_loan_and_a_wizard_loan_are_duplicates_named_together(): void
    {
        $imported = Loan::factory()->create([
            'borrower_id' => $this->member->id,
            'branch_id' => $this->branch->id,
            'external_loan_no' => 'COOP-77',
            'imported_arrears_baseline' => '2026-06-30',
            'start_date' => '2026-01-15',
            'principal_amount' => '12000.00',
            'status' => 'ongoing',
        ]);
        $wizard = $this->registered(['external_loan_no' => null, 'confirm_duplicate' => true]);

        $this->assertSame('EXST-00001', $wizard->loan_account_number);
        $this->assertSame(
            'This member already has loans COOP-77 and EXST-00001, released Jan 15, 2026 for ₱12,000.00. Check that this is a different loan, or save anyway.',
            PossibleDuplicateLoan::sentence(PossibleDuplicateLoan::find($this->member->id, '2026-01-15', 1200000), '2026-01-15', 1200000),
        );

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();
        $this->step($id, 'details', $this->details(['external_loan_no' => null]))
            ->assertUnprocessable()
            ->assertJsonPath('duplicate_of.display_numbers', [(string) $imported->external_loan_no, 'EXST-00001']);
    }

    public function test_more_than_three_matches_read_and_n_more(): void
    {
        foreach (['A-1', 'A-2', 'A-3', 'A-4', 'A-5'] as $number) {
            Loan::factory()->create([
                'borrower_id' => $this->member->id,
                'external_loan_no' => $number,
                'start_date' => '2026-01-15',
                'principal_amount' => '10000.00',
            ]);
        }

        $this->saveEntry(['external_loan_no' => null])->assertUnprocessable()
            ->assertJsonPath('message', 'This member already has loans A-1, A-2, A-3 and 2 more, released Jan 15, 2026 for ₱10,000.00. Check that this is a different loan, or save anyway.')
            ->assertJsonPath('duplicate_of.display_numbers', ['A-1', 'A-2', 'A-3', 'A-4', 'A-5']);
    }

    public function test_a_new_match_after_step_2_asks_again_even_when_one_was_confirmed(): void
    {
        $this->registered();

        $id = $this->draft(['external_loan_no' => null, 'confirm_duplicate' => true]);
        $this->reconcile($id, $this->matchingRecord())->assertOk();

        // Another loan with the same figures is saved after step 2.
        $this->registered(['external_loan_no' => 'OLD-0009', 'confirm_duplicate' => true]);

        $this->confirm($id)->assertUnprocessable()
            ->assertJsonPath('code', 'possible_duplicate')
            ->assertJsonPath('duplicate_of.display_numbers', ['EXST-00001', 'EXST-00002']);

        $this->confirm($id, body: ['confirm_duplicate' => true])->assertCreated()->assertJsonPath('data.display_number', 'EXST-00003');
        $row = AuditLog::query()->where('action', 'existing_loan_registered')->latest('id')->firstOrFail();
        $this->assertSame('EXST-00001, EXST-00002', $row->new_values['saved_beside_possible_duplicate']);
        $this->assertStringContainsString('saved anyway beside possible duplicates EXST-00001 and EXST-00002', $row->description);
    }

    public function test_a_drafts_loan_no_reads_assigned_on_save(): void
    {
        $draft = $this->draft(['external_loan_no' => 'OLD-0007']);

        $row = collect($this->getJson('/api/existing-loans/registrations?status=draft')->assertOk()->json('data'))->firstWhere('id', $draft);
        $this->assertSame(RegistrationPresenter::ASSIGNED_ON_SAVE, $row['loan_number']);
        $this->assertSame('OLD-0007', $row['previous_loan_no']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function saveKeyed(string $key, array $overrides = []): TestResponse
    {
        return $this->postJson('/api/existing-loans', $this->entry($overrides), ['Idempotency-Key' => $key]);
    }
}
