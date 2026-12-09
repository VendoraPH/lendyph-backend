<?php

namespace Tests\Feature;

use App\Models\Borrower;
use App\Models\Fee;
use App\Models\Loan;
use App\Models\LoanApprovalStep;
use App\Models\LoanProduct;
use App\Models\User;
use App\Services\LoanReleaseFeeService;
use App\Services\LoanService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * One insurance premium per loan, caught while the loan can still be fixed
 * (ClickUp 14zfbg0fydy, the money review of #444).
 *
 * A premium typed on the application on top of a Settings fee named
 * "Insurance Premium" passed create, edit, submit and every approval, and was
 * refused only at release, where an approved loan can no longer be edited.
 * Now the form preview shows the refusal (`deductions.error`), create and
 * edit refuse it (422 on `deductions`), submit refuses a draft whose product
 * started charging a premium since, and each approval step refuses a loan in
 * review and asks for it to be sent back.
 */
class TwoInsurancePremiumsRefusedBeforeReleaseTest extends TestCase
{
    use SetupLendyPH;

    private const PRODUCT_CHARGES_ONE = 'This product already charges an insurance premium (₱750.00, from Fees settings). Remove the one typed in the deductions (Insurance Premium, ₱500.00).';

    private const SEND_IT_BACK = ' Send it back so its deductions can be fixed.';

    /** draftUnderAFormulaPremium() once its rate is 4%: the formula premium charges ₱500.00. */
    private const FORMULA_CHARGES_ONE = 'This product already charges an insurance premium (₱500.00, from Fees settings). Remove the one typed in the deductions (Insurance Premium, ₱500.00).';

    private Borrower $borrower;

    private LoanProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->borrower = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $this->product = LoanProduct::factory()->create([
            'interest_rate' => 3.0,
            'interest_method' => 'straight',
            'term' => 6,
            'min_term' => 3,
            'max_term' => 12,
            'frequency' => 'monthly',
            'processing_fee' => 0,
            'service_fee' => 0,
            'notarial_fee' => 0,
            'min_amount' => 0,
        ]);
    }

    public function test_the_form_preview_shows_the_refusal_its_save_would_give(): void
    {
        $this->settingsPremium(750);

        $this->postJson('/api/loans/preview', $this->payload([$this->typed(500)]))
            ->assertOk()
            ->assertJsonPath('data.deductions.error', self::PRODUCT_CHARGES_ONE)
            ->assertJsonPath('data.deductions.net_proceeds', null);

        $this->postJson('/api/loans/preview', $this->payload([]))
            ->assertOk()
            ->assertJsonPath('data.deductions.error', null)
            ->assertJsonPath('data.deductions.configured_fees.0.name', 'Insurance Premium');
    }

    public function test_a_create_adding_a_second_premium_is_refused_and_creates_nothing(): void
    {
        $this->settingsPremium(750);

        $this->postJson('/api/loans', $this->payload([$this->typed(500)]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE);

        $this->assertSame(0, Loan::query()->where('borrower_id', $this->borrower->id)->count());
    }

    /**
     * The create and the form preview name what to take out, and from where.
     *
     * @param  list<array{name: string, amount: int, type: string}>|null  $typed
     * @param  array<string, int>  $fees  Settings fees, name => pesos (names are unique, so the second one is spelt differently)
     */
    #[DataProvider('refusalsWhileTheApplicationCanBeEdited')]
    public function test_create_and_its_preview_name_what_to_take_out(?array $typed, array $fees, string $refusal): void
    {
        foreach ($fees as $name => $amount) {
            $this->settingsPremium($amount, $name);
        }

        $this->postJson('/api/loans', $this->payload($typed))
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', $refusal);
        $this->postJson('/api/loans/preview', $this->payload($typed))
            ->assertOk()
            ->assertJsonPath('data.deductions.error', $refusal);
    }

    /** @return array<string, array{0: list<array{name: string, amount: int, type: string}>|null, 1: array<string, int>, 2: string}> */
    public static function refusalsWhileTheApplicationCanBeEdited(): array
    {
        $typed = fn (int $amount): array => ['name' => 'Insurance Premium', 'amount' => $amount, 'type' => 'fixed'];

        return [
            'two typed' => [
                [$typed(750), $typed(500)], [],
                'The deductions carry two insurance premiums (Insurance Premium, ₱750.00; Insurance Premium, ₱500.00). Keep only one.',
            ],
            // Each typed one by its own name, as stored.
            'one Settings fee and two typed' => [
                [$typed(500), ['name' => 'INSURANCE PREMIUM', 'amount' => 200, 'type' => 'fixed']], ['Insurance Premium' => 750],
                'This product already charges an insurance premium (₱750.00, from Fees settings). Remove the ones typed in the deductions (Insurance Premium, ₱500.00; INSURANCE PREMIUM, ₱200.00).',
            ],
            'two Settings fees' => [
                null, ['Insurance Premium' => 750, 'Insurance-Premium' => 300],
                'This product already charges two insurance premiums (₱750.00 and ₱300.00, from Fees settings). Keep only one in Settings → Fees.',
            ],
            'two Settings fees and one typed' => [
                [$typed(500)], ['Insurance Premium' => 750, 'Insurance-Premium' => 300],
                'This product already charges two insurance premiums (₱750.00 and ₱300.00, from Fees settings). Keep only one in Settings → Fees, and remove the one typed in the deductions (Insurance Premium, ₱500.00).',
            ],
        ];
    }

    public function test_an_edit_adding_a_second_premium_is_refused_and_changes_nothing(): void
    {
        $this->settingsPremium(750);
        $loan = $this->draft([]);

        $this->putJson("/api/loans/{$loan->id}", ['deductions' => [$this->typed(500)]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE);
        $this->assertSame([], $loan->fresh()->deductions);

        $this->putJson("/api/loans/{$loan->id}", ['deductions' => [['name' => 'Processing Fee', 'amount' => 1, 'type' => 'percentage']]])
            ->assertOk();
    }

    /** As for a rate the product's range has since left: an edit that leaves the premiums alone still saves. */
    public function test_an_edit_leaving_the_deductions_alone_still_saves(): void
    {
        $loan = $this->draft([$this->typed(500)]);
        $this->settingsPremium(750);

        $this->putJson("/api/loans/{$loan->id}", ['purpose' => 'School fees'])->assertOk();

        $this->putJson("/api/loans/{$loan->id}", ['principal_amount' => 40000])
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE);
        $this->assertSame('50000.00', (string) $loan->fresh()->principal_amount);
    }

    public function test_submit_refuses_a_draft_whose_product_started_charging_a_premium_since(): void
    {
        $loan = $this->draft([$this->typed(500)]);
        $this->settingsPremium(750);

        $this->patchJson("/api/loans/{$loan->id}/submit")
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE);

        $this->assertSame('draft', $loan->fresh()->status);
        $this->assertSame(0, LoanApprovalStep::query()->where('loan_id', $loan->id)->count());
    }

    /**
     * Each approval step refuses a loan in review and asks for a send-back;
     * the re-submit reads as the application again, and once the deductions
     * are fixed the loan goes on.
     */
    public function test_each_approval_step_refuses_it_and_asks_for_a_send_back(): void
    {
        $loan = $this->draft([$this->typed(500)]);
        app(LoanService::class)->submitForReview($loan, $this->admin);
        $this->settingsPremium(750);
        $step = $this->pendingStep($loan);

        $this->patchJson("/api/loans/{$loan->id}/approval-steps/{$step->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE.self::SEND_IT_BACK);
        $this->patchJson("/api/loans/{$loan->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE.self::SEND_IT_BACK);
        $this->assertSame(LoanApprovalStep::STATUS_PENDING, $step->fresh()->status);
        $this->assertSame('for_review', $loan->fresh()->status);

        $this->patchJson("/api/loans/{$loan->id}/approval-steps/{$step->id}/send-back", [
            'target_step_order' => 0,
            'remarks' => 'Two insurance premiums.',
        ])->assertOk();
        $resubmit = $this->pendingStep($loan);
        $this->assertSame(LoanApprovalStep::KIND_SUBMIT, $resubmit->kind);

        $this->patchJson("/api/loans/{$loan->id}/approval-steps/{$resubmit->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE);

        $this->putJson("/api/loans/{$loan->id}", ['deductions' => []])->assertOk();
        $this->patchJson("/api/loans/{$loan->id}/approval-steps/{$resubmit->id}/approve")->assertOk();
    }

    public function test_the_chairs_edit_adding_a_second_premium_is_refused(): void
    {
        $this->settingsPremium(750);
        $loan = $this->draft(null);
        app(LoanService::class)->submitForReview($loan, $this->admin);
        [$chair, $version] = $this->atTheChairsStep($loan);

        $this->actingAs($chair)->postJson("/api/loans/{$loan->id}/approval-edit/preview", ['deductions' => [$this->typed(500)]])
            ->assertOk()
            ->assertJsonPath('data.deductions.error', self::PRODUCT_CHARGES_ONE);
        $this->actingAs($chair)->patchJson("/api/loans/{$loan->id}/approval-edit", ['deductions' => [$this->typed(500)], 'version' => $version])
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::PRODUCT_CHARGES_ONE);
        $this->assertSame([], $loan->fresh()->deductions);
    }

    /**
     * A Settings premium written as a formula that reads the loan's rate can
     * start charging after an edit of the rate alone (the money re-review of
     * #444): that edit is refused in words, as one adding a premium is.
     */
    public function test_a_rate_only_edit_that_starts_a_formula_premium_is_refused(): void
    {
        $loan = $this->draftUnderAFormulaPremium();

        $this->putJson("/api/loans/{$loan->id}", ['interest_rate' => 4])
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::FORMULA_CHARGES_ONE);
        $this->assertEquals(3, (float) $loan->fresh()->interest_rate);

        $this->putJson("/api/loans/{$loan->id}", ['interest_rate' => 4, 'deductions' => []])->assertOk();
        $this->assertEquals(4, (float) $loan->fresh()->interest_rate);
    }

    /** The Chair's edit of the rate alone, likewise. */
    public function test_a_rate_only_chairs_edit_that_starts_a_formula_premium_is_refused(): void
    {
        $loan = $this->draftUnderAFormulaPremium();
        app(LoanService::class)->submitForReview($loan, $this->admin);
        [$chair, $version] = $this->atTheChairsStep($loan);

        $this->actingAs($chair)->patchJson("/api/loans/{$loan->id}/approval-edit", ['interest_rate' => 4, 'version' => $version])
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', self::FORMULA_CHARGES_ONE);
        $this->assertEquals(3, (float) $loan->fresh()->interest_rate);
    }

    /** One premium, from Settings, passes the preview, create, edit, submit, every approval step and release. */
    public function test_a_single_premium_passes_every_step_to_release(): void
    {
        $this->settingsPremium(750);

        $this->postJson('/api/loans/preview', $this->payload([]))->assertOk()->assertJsonPath('data.deductions.error', null);
        $id = $this->postJson('/api/loans', $this->payload([]))->assertCreated()->json('data.id');
        $this->putJson("/api/loans/{$id}", ['deductions' => [['name' => 'Processing Fee', 'amount' => 1, 'type' => 'percentage']]])->assertOk();
        $this->patchJson("/api/loans/{$id}/submit")->assertOk();

        for ($steps = 0; Loan::findOrFail($id)->status === 'for_review' && $steps < 10; $steps++) {
            $this->patchJson("/api/loans/{$id}/approval-steps/{$this->pendingStep(Loan::findOrFail($id))->id}/approve")->assertOk();
        }

        $this->assertSame('approved', Loan::findOrFail($id)->status);
        $this->getJson("/api/loans/{$id}/deductions-preview")
            ->assertOk()
            ->assertJsonPath('data.insurance_in_deductions.amount', '750.00');
        $this->patchJson("/api/loans/{$id}/release", [])->assertOk();

        $premiums = LoanReleaseFeeService::premiumItems(Loan::findOrFail($id)->deductions);
        $this->assertCount(1, $premiums);
        $this->assertSame(750_00, $premiums[0]['centavos']);
    }

    /**
     * @param  list<array{name: string, amount: int, type: string}>|null  $deductions
     * @return array<string, mixed>
     */
    private function payload(?array $deductions): array
    {
        return array_filter([
            'borrower_id' => $this->borrower->id,
            'loan_product_id' => $this->product->id,
            'principal_amount' => 50000,
            'term' => 6,
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'deductions' => $deductions,
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @param  list<array{name: string, amount: int, type: string}>|null  $deductions */
    private function draft(?array $deductions): Loan
    {
        return app(LoanService::class)->createLoan($this->payload($deductions), $this->admin);
    }

    /**
     * A draft at 3% a month carrying a premium typed on the application, under
     * a Settings premium written as a formula that reads the rate: ₱0.00 at 3%
     * (no premium), ₱500.00 at 4%.
     */
    private function draftUnderAFormulaPremium(): Loan
    {
        $product = LoanProduct::factory()->create([
            'interest_rate' => 4.0,
            'min_interest_rate' => 2.0,
            'interest_method' => 'straight',
            'term' => 6,
            'min_term' => 3,
            'max_term' => 12,
            'frequency' => 'monthly',
            'processing_fee' => 0,
            'service_fee' => 0,
            'notarial_fee' => 0,
            'min_amount' => 0,
        ]);
        Fee::create([
            'name' => 'Insurance Premium',
            'type' => 'formula',
            'value' => 0,
            'per_month' => false,
            'formula_expression' => 'Loan Amount × (Interest Rate − 3) ÷ 100',
            'applicable_product_ids' => [$product->id],
        ]);

        return app(LoanService::class)->createLoan([
            ...$this->payload([$this->typed(500)]),
            'loan_product_id' => $product->id,
            'interest_rate' => 3,
        ], $this->admin);
    }

    /**
     * Takes a submitted `$loan` to the Chair's step (the manager approves the
     * first one): the Chair, and the version their edit is made from.
     *
     * @return array{0: User, 1: string}
     */
    private function atTheChairsStep(Loan $loan): array
    {
        $manager = User::factory()->inBranches($this->branch)->create();
        $manager->assignRole('manager');
        $chair = User::factory()->inBranches($this->branch)->create();
        $chair->assignRole('bod1');
        $this->actingAs($manager)->patchJson("/api/loans/{$loan->id}/approval-steps/{$this->pendingStep($loan)->id}/approve")->assertOk();

        return [$chair, (string) $this->actingAs($chair)->getJson("/api/loans/{$loan->id}/approval-edit")->assertOk()->json('data.version')];
    }

    private function settingsPremium(int $amount, string $name = 'Insurance Premium'): Fee
    {
        return Fee::create(['name' => $name, 'type' => 'fixed', 'value' => $amount]);
    }

    /** @return array{name: string, amount: int, type: string} */
    private function typed(int $amount): array
    {
        return ['name' => 'Insurance Premium', 'amount' => $amount, 'type' => 'fixed'];
    }

    private function pendingStep(Loan $loan): LoanApprovalStep
    {
        return LoanApprovalStep::query()
            ->where('loan_id', $loan->id)
            ->where('status', LoanApprovalStep::STATUS_PENDING)
            ->orderByDesc('round')
            ->firstOrFail();
    }
}
