<?php

namespace Tests\Feature\ExistingLoans;

use App\Models\AuditLog;
use App\Models\Loan;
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
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->value('last_number'));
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
            ->assertJsonPath('data.possible_duplicate', ['code' => 'possible_duplicate', 'display_number' => 'EXST-00001', 'message' => $sentence])
            ->assertJsonFragment(['field' => 'possible_duplicate', 'message' => $sentence]);

        $this->saveEntry(['external_loan_no' => null, 'confirm_duplicate' => false])->assertUnprocessable()->assertExactJson([
            'message' => $sentence,
            'code' => 'possible_duplicate',
            'errors' => ['possible_duplicate' => [$sentence]],
            'duplicate_of' => ['display_number' => 'EXST-00001'],
        ]);
        $this->assertSame(1, Loan::query()->count() - Loan::query()->whereNull('loan_account_number')->count());
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->value('last_number'));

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
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->value('last_number'));

        $this->confirm($id, body: ['confirm_duplicate' => true])->assertCreated()->assertJsonPath('data.display_number', 'EXST-00002');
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
