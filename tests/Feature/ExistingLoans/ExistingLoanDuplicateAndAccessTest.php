<?php

namespace Tests\Feature\ExistingLoans;

use App\Http\Requests\Loan\ExistingLoanRequest;
use App\Models\Borrower;
use App\Models\Branch;
use App\Models\Loan;
use App\Services\ExistingLoans\ExistingLoanEntry;
use App\Services\MenuVisibility\MenuModules;
use App\Services\MenuVisibility\MenuVisibility;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\BuildsExistingLoans;

/**
 * Contract tests 5 and 6: a Loan No. already on file is refused, and only
 * Data Import staff who can create loans reach the routes, for members they
 * can see, while Data Import is shown.
 */
class ExistingLoanDuplicateAndAccessTest extends TestCase
{
    use BuildsExistingLoans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpExistingLoans();
    }

    // ── Duplicates ───────────────────────────────────────────────────────

    public function test_the_same_loan_no_in_another_case_or_with_spaces_is_refused(): void
    {
        $this->saveEntry(['external_loan_no' => 'MCC-0001'])->assertCreated();

        foreach (['mcc-0001', '  MCC-0001  ', 'Mcc-0001'] as $loanNo) {
            $response = $this->saveEntry(['external_loan_no' => $loanNo])->assertStatus(422);

            $this->assertSame(
                ['Previous loan no. '.trim($loanNo)." is already on file as EXST-00001, for {$this->member->full_name} ({$this->member->borrower_code})."],
                $response->json('errors.external_loan_no'),
            );
        }

        $this->previewEntry(['external_loan_no' => 'mcc-0001'])->assertStatus(422)->assertJsonValidationErrors(['external_loan_no']);
        $this->assertSame(1, Loan::query()->where('external_loan_no', 'MCC-0001')->count());
    }

    public function test_a_duplicate_names_no_member_the_caller_cannot_see(): void
    {
        $far = Branch::factory()->create();
        $farMember = Borrower::factory()->create(['branch_id' => $far->id]);
        $this->saveEntry(['borrower_id' => $farMember->id, 'external_loan_no' => 'FAR-1'])->assertCreated();

        $this->actingAs($this->staffWith(['imports:process', 'loans:create', 'loans:view'], [$this->branch->id]));

        $this->saveEntry(['external_loan_no' => 'far-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['external_loan_no' => 'Previous loan no. far-1 is already on file as EXST-00001.']);
    }

    public function test_a_lendy_loan_or_application_number_is_refused(): void
    {
        $loan = $this->createReleasedLoan(['start_date' => '2026-11-02']);

        foreach ([$loan->loan_account_number, strtolower($loan->application_number)] as $number) {
            $this->assertNotNull($number);

            $this->saveEntry(['external_loan_no' => $number])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['external_loan_no' => "Previous loan no. {$number} is a number Lendy already gave one of its own loans. Use the number from your records, or leave it blank."]);
        }
    }

    public function test_a_race_on_the_loan_no_index_answers_409_in_words(): void
    {
        // Another save with the same Loan No. lands between this save's
        // duplicate check and its insert.
        Loan::creating(function (Loan $loan): void {
            if ($loan->external_loan_no !== 'RACE-1' || DB::table('loans')->where('external_loan_no', 'RACE-1')->exists()) {
                return;
            }

            DB::table('loans')->insert(array_merge($loan->getAttributes(), ['application_number' => 'LA-999999', 'loan_account_number' => null]));
        });

        $this->saveEntry(['external_loan_no' => 'RACE-1'])
            ->assertStatus(409)
            ->assertExactJson(['message' => ExistingLoanEntry::CONFLICT]);

        $this->assertFalse(Loan::query()->where('external_loan_no', 'RACE-1')->exists());
    }

    // ── Access ───────────────────────────────────────────────────────────

    public function test_both_permissions_are_needed(): void
    {
        foreach ([['loans:create', 'loans:view'], ['imports:process', 'loans:view']] as $permissions) {
            $this->actingAs($this->staffWith($permissions, [$this->branch->id]));

            $this->previewEntry()->assertForbidden()->assertJsonPath('message', ExistingLoanRequest::REFUSAL);
            $this->saveEntry()->assertForbidden()->assertJsonPath('message', ExistingLoanRequest::REFUSAL);
        }

        $this->actingAs($this->staffWith(['imports:process', 'loans:create'], [$this->branch->id]));
        $this->previewEntry()->assertOk();
        $this->saveEntry()->assertCreated();
    }

    public function test_another_branchs_member_answers_404(): void
    {
        $far = Branch::factory()->create();
        $farMember = Borrower::factory()->create(['branch_id' => $far->id]);

        $this->actingAs($this->staffWith(['imports:process', 'loans:create'], [$this->branch->id]));

        $this->previewEntry(['borrower_id' => $farMember->id])->assertNotFound()->assertJsonPath('message', ExistingLoanRequest::MEMBER_NOT_FOUND);
        $this->saveEntry(['borrower_id' => $farMember->id])->assertNotFound();
        $this->saveEntry(['borrower_id' => 99999999])->assertNotFound();

        $this->assertFalse(Loan::query()->where('external_loan_no', 'MCC-0001')->exists());
    }

    public function test_both_routes_answer_404_while_data_import_is_hidden(): void
    {
        app(MenuVisibility::class)->save(['data_import'], $this->admin);

        $this->previewEntry()->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->saveEntry()->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->assertFalse(Loan::query()->where('external_loan_no', 'MCC-0001')->exists());

        app(MenuVisibility::class)->save([], $this->admin);

        $this->previewEntry()->assertOk();
        $this->saveEntry()->assertCreated();
    }

    public function test_the_page_belongs_to_data_import(): void
    {
        $this->assertSame('data_import', MenuModules::forPage('/loans/existing/new'));
        $this->assertSame('loans', MenuModules::forPage('/loans/new'));
    }
}
