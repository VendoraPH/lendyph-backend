<?php

namespace Tests\Feature\ExistingLoans;

use App\Http\Controllers\Api\ExistingLoanController;
use App\Models\AuditLog;
use App\Models\ExistingLoanRegistration;
use App\Models\Loan;
use App\Services\ExistingLoans\ExistingLoanNumbers;
use App\Services\MenuVisibility\MenuVisibility;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\BuildsRegistrations;

/**
 * CRM task LLMP-1: an existing loan registered in the app (the Existing Loans
 * wizard or the Add Existing Loan quick entry) gets the next EXST- number in
 * `loans.loan_account_number`, given only when its save commits. The
 * previous loan no. is optional; the client can't set the number;
 * `GET /existing-loans/next-number` previews it and reserves nothing.
 */
class ExistingLoanNumberTest extends TestCase
{
    use BuildsRegistrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
    }

    public function test_quick_entry_loans_are_numbered_from_exst_00001_one_after_another(): void
    {
        $first = $this->saveEntry()->assertCreated();
        $first->assertExactJson([
            'message' => 'Loan EXST-00001 added.',
            'data' => ['id' => $first->json('data.id'), 'display_number' => 'EXST-00001', 'loan_account_number' => 'EXST-00001'],
        ]);

        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00002');
        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => null])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00003');

        $loan = Loan::query()->findOrFail($first->json('data.id'));
        $this->assertSame('EXST-00001', $loan->loan_account_number);
        $this->assertSame('MCC-0001', $loan->external_loan_no);
        $this->assertSame('EXST-00001', $loan->displayNumber());
        $this->assertStringStartsWith('LA-', (string) $loan->application_number);
        $this->assertSame(3, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));
    }

    public function test_the_previous_loan_no_is_optional_and_still_refused_when_already_on_file(): void
    {
        $response = $this->saveEntry(['external_loan_no' => null])->assertCreated();
        $loan = Loan::query()->findOrFail($response->json('data.id'));
        $this->assertNull($loan->external_loan_no);
        $this->assertTrue($loan->isImported(), 'the as-of date keeps every imported-loan rule');

        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => '   '])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00002');

        $this->saveEntry(['confirm_duplicate' => true])->assertCreated();
        $this->saveEntry(['external_loan_no' => ' mcc-0001 '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['external_loan_no' => 'Previous loan no. mcc-0001 is already on file as EXST-00003']);

        // Lendy's own numbers can't be typed as a previous loan no.
        $this->saveEntry(['external_loan_no' => 'exst-00001'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['external_loan_no' => 'is a number Lendy already gave one of its own loans']);
    }

    public function test_a_refused_or_failed_save_uses_no_number(): void
    {
        $this->saveEntry()->assertCreated();

        $this->saveEntry(['external_loan_no' => 'MCC-0001'])->assertUnprocessable();
        $this->saveEntry(['external_loan_no' => 'MCC-0002', 'principal_balance' => '0.00', 'interest_balance' => '0.00'])->assertUnprocessable();
        $this->saveEntry(['external_loan_no' => 'MCC-0002', 'principal_amount' => null])->assertUnprocessable();

        // A failure after the number was given rolls it back with the loan.
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'insert into `billable_events`')) {
                throw new RuntimeException('billing down');
            }
        });
        $this->withoutExceptionHandling();

        try {
            $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002']);
            $this->fail('The save should have failed.');
        } catch (RuntimeException $failed) {
            $this->assertSame('billing down', $failed->getMessage());
        }

        $this->assertFalse(Loan::query()->where('external_loan_no', 'MCC-0002')->exists());
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));
        $this->assertSame('EXST-00002', app(ExistingLoanNumbers::class)->next());
    }

    public function test_previews_drafts_and_discards_use_no_number(): void
    {
        $this->previewEntry()->assertOk();
        $this->previewEntry(['external_loan_no' => null])->assertOk();

        $draft = $this->draft();
        $this->preview($draft)->assertOk();
        $this->reconcile($draft, $this->matchingRecord())->assertOk();
        $discarded = $this->draft(['external_loan_no' => 'OLD-0002']);
        $this->deleteJson("/api/existing-loans/registrations/{$discarded}")->assertSuccessful();

        $this->assertSame(0, DB::table('loan_number_sequences')->where('prefix', 'EXST')->count());
        $this->getJson('/api/existing-loans/next-number')->assertOk()->assertExactJson(['next' => 'EXST-00001']);

        $this->assertSame('EXST-00001', Loan::query()->findOrFail($this->confirm($draft)->assertCreated()->json('data.id'))->loan_account_number);
    }

    public function test_the_wizard_and_the_quick_entry_share_one_series(): void
    {
        $registered = $this->registered();
        $this->assertSame('EXST-00001', $registered->loan_account_number);
        $this->assertSame('OLD-0001', $registered->external_loan_no);
        $this->assertSame(Loan::REGISTRATION_SOURCE_EXISTING_LOAN, $registered->registration_source);

        $this->saveEntry()->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00002');

        $second = $this->registered(['external_loan_no' => null, 'confirm_duplicate' => true]);

        $this->assertSame('EXST-00003', $second->loan_account_number);
        $this->assertNull($second->external_loan_no);

        $row = $this->getJson('/api/existing-loans/registrations?search=exst-00003')->assertOk()->json('data.0');
        $this->assertSame('EXST-00003', $row['loan_number']);
        $this->assertNull($row['previous_loan_no']);
        $this->assertSame(ExistingLoanRegistration::STATUS_REGISTERED, $row['status']);
    }

    public function test_a_sent_loan_account_number_is_never_stored(): void
    {
        $this->saveEntry(['loan_account_number' => 'EXST-99999'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00001');

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();
        $this->step($id, 'details', $this->details(['loan_account_number' => 'LN-000001']))->assertOk();
        $this->assertArrayNotHasKey('loan_account_number', ExistingLoanRegistration::query()->findOrFail($id)->payload['details']);

        $this->assertFalse(Loan::query()->whereIn('loan_account_number', ['EXST-99999', 'LN-000001'])->exists());
    }

    public function test_the_series_starts_above_an_exst_number_already_on_file_and_skips_numbers_in_use(): void
    {
        // A loan numbered before the series row existed, and an imported
        // loan whose file Loan No. reads like one.
        $this->saveEntry()->assertCreated();
        Loan::query()->where('external_loan_no', 'MCC-0001')->update(['loan_account_number' => 'EXST-00041']);
        DB::table('loan_number_sequences')->where('prefix', 'EXST')->delete();

        $this->getJson('/api/existing-loans/next-number')->assertOk()->assertExactJson(['next' => 'EXST-00042']);
        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00042');

        // An imported loan whose file Loan No. is the next number, written
        // another way (any case, no padding): compared by value, so skipped.
        Loan::query()->where('external_loan_no', 'MCC-0002')->update(['external_loan_no' => 'exst-43']);
        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0003'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00044');
        $this->assertSame(44, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));
    }

    public function test_the_number_widens_past_99999(): void
    {
        DB::table('loan_number_sequences')->insert(['prefix' => 'EXST', 'last_number' => 99999]);

        $this->saveEntry()->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-100000');
        $this->assertSame(100000, ExistingLoanNumbers::parse('exst-100000'));
    }

    public function test_the_audit_rows_name_the_number(): void
    {
        $this->saveEntry()->assertCreated();
        $added = AuditLog::query()->where('action', 'existing_loan_added')->latest('id')->firstOrFail();
        $this->assertStringStartsWith('Existing loan EXST-00001 (previous loan no. MCC-0001) added for ', $added->description);
        $this->assertSame('EXST-00001', $added->new_values['loan_account_number']);

        $this->registered(['external_loan_no' => null]);
        $registered = AuditLog::query()->where('action', 'existing_loan_registered')->latest('id')->firstOrFail();
        $this->assertStringStartsWith('Existing loan EXST-00002 registered for ', $registered->description);
        $this->assertSame('EXST-00002', $registered->new_values['loan_account_number']);
    }

    public function test_the_next_number_is_read_only(): void
    {
        $this->getJson('/api/existing-loans/next-number')->assertOk()->assertExactJson(['next' => 'EXST-00001']);
        $this->getJson('/api/existing-loans/next-number')->assertOk()->assertExactJson(['next' => 'EXST-00001']);
        $this->assertSame(0, DB::table('loan_number_sequences')->where('prefix', 'EXST')->count());

        $this->saveEntry()->assertCreated();
        $this->getJson('/api/existing-loans/next-number')->assertOk()->assertExactJson(['next' => 'EXST-00002']);
        $this->getJson('/api/existing-loans/next-number')->assertOk()->assertExactJson(['next' => 'EXST-00002']);
        $this->assertSame(1, (int) DB::table('loan_number_sequences')->where('prefix', 'EXST')->value('last_number'));
    }

    public function test_the_next_number_needs_either_forms_permissions_and_a_form_switched_on(): void
    {
        $wizard = $this->staffWith(['existing_loans:create'], [$this->branch->id]);
        $quick = $this->staffWith(['imports:process', 'loans:create'], [$this->branch->id]);
        $neither = $this->staffWith(['imports:process', 'loans:view', 'existing_loans:view'], [$this->branch->id]);
        $url = '/api/existing-loans/next-number';

        $this->actingAs($wizard)->getJson($url)->assertOk()->assertExactJson(['next' => 'EXST-00001']);
        $this->actingAs($quick)->getJson($url)->assertOk();
        $this->actingAs($neither)->getJson($url)->assertForbidden()->assertJsonPath('message', ExistingLoanController::NEXT_NUMBER_REFUSAL);

        // The wizard switched off: only the quick entry's permissions count.
        config(['existing_loans.enabled' => false]);
        $this->actingAs($wizard)->getJson($url)->assertForbidden();
        $this->actingAs($quick)->getJson($url)->assertOk();

        // Both forms off: the route answers as one that doesn't exist.
        app(MenuVisibility::class)->save(['data_import'], $this->admin);
        $this->actingAs($quick)->getJson($url)->assertNotFound();
        $this->actingAs($this->admin)->getJson($url)->assertNotFound();

        // The wizard back on, Data Import still hidden.
        config(['existing_loans.enabled' => true]);
        $this->actingAs($wizard)->getJson($url)->assertOk();
        $this->actingAs($quick)->getJson($url)->assertForbidden();

        // Existing Loans hidden in the menu, as the switch off.
        app(MenuVisibility::class)->save(['loans.existing_loans', 'data_import'], $this->admin);
        $this->actingAs($wizard)->getJson($url)->assertNotFound();
    }

    public function test_a_blank_previous_loan_no_sent_as_null_means_none_on_every_form(): void
    {
        $this->previewEntry(['external_loan_no' => null])->assertOk()->assertJsonMissingValidationErrors(['external_loan_no']);
        $this->saveEntry(['external_loan_no' => null])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00001');
        $this->assertNull(Loan::query()->where('loan_account_number', 'EXST-00001')->value('external_loan_no'));

        $id = $this->startDraft();
        $this->step($id, 'member', ['borrower_id' => $this->member->id])->assertOk();
        $this->step($id, 'details', $this->details(['external_loan_no' => null]))->assertOk();
        $this->assertNull(ExistingLoanRegistration::query()->findOrFail($id)->payload['details']['external_loan_no']);
    }

    /**
     * Release numbers from the highest LN- number only. An EXST- number on file
     * never moves the LN- series, nor does any other number, even one that
     * sorts above LN- (EXST- itself always sorts below it).
     */
    public function test_an_exst_or_other_number_on_file_never_moves_the_ln_series(): void
    {
        $this->saveEntry()->assertCreated();
        Loan::query()->where('loan_account_number', 'EXST-00001')->update(['loan_account_number' => 'EXST-99999999']);
        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0002'])->assertCreated();
        Loan::query()->where('external_loan_no', 'MCC-0002')->update(['loan_account_number' => 'ZZ-000500']);

        $this->assertSame('LN-000001', $this->createReleasedLoan()->fresh()->loan_account_number);
        $this->assertSame('LN-000002', $this->createReleasedLoan()->fresh()->loan_account_number);
    }

    public function test_new_applications_keep_the_ln_series(): void
    {
        $this->saveEntry()->assertCreated();
        $this->registered();

        $first = $this->createReleasedLoan();
        $this->assertSame('LN-000001', $first->fresh()->loan_account_number);
        $this->assertStringStartsWith('LA-', (string) $first->application_number);

        $second = $this->createReleasedLoan();
        $this->assertSame('LN-000002', $second->fresh()->loan_account_number);

        $this->saveEntry(['confirm_duplicate' => true, 'external_loan_no' => 'MCC-0009'])->assertCreated()->assertJsonPath('data.loan_account_number', 'EXST-00003');
    }
}
