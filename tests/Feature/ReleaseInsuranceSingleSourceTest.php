<?php

namespace Tests\Feature;

use App\Models\AccountingJournal;
use App\Models\Borrower;
use App\Models\Fee;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Services\DisclosureService;
use App\Services\LoanService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\PostsJournals;
use Tests\Traits\SetupLendyPH;

/**
 * One insurance premium per release (ClickUp 14zfbg0fydy).
 *
 * A fee in Settings → Fees named "Insurance Premium" is withheld at release
 * (LoanReleaseFeeService), booked to 2040 Insurance Premium Payable and
 * disclosed as the loan's insurance premium. The Release dialog's own
 * Insurance Premium section knows nothing of it: the release preview names no
 * premium, so the section shows blank, and a percentage typed there is
 * withheld on top, as a second "Insurance Premium" on 2040. The same happens
 * when the application already carries an "Insurance Premium" deduction.
 *
 * The approved plan (D1a-D6a): the premium the deductions already carry is
 * the loan's only premium, the previews name it for the dialog
 * (`insurance_in_deductions`), and a second premium typed in the dialog is
 * refused (422 on `insurance_premium_percentage`) by the release and by its
 * preview. Deductions that already carry more than one premium are refused
 * at release and in both previews (422 on `deductions`), naming the way out
 * for an approved loan; create, edit, submit and approval refuse them
 * earlier (TwoInsurancePremiumsRefusedBeforeReleaseTest).
 */
class ReleaseInsuranceSingleSourceTest extends TestCase
{
    use PostsJournals, SetupLendyPH;

    private const FROM_FEES_SETTINGS = "This loan's insurance premium of ₱750.00 is already in its deductions (Insurance Premium, from Fees settings). Leave the percentage blank, or remove that fee in Settings → Fees.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        $this->seedChartOfAccounts();
    }

    public function test_a_release_refuses_the_dialogs_premium_when_a_catalog_insurance_premium_applies(): void
    {
        Fee::create(['name' => 'Insurance Premium', 'type' => 'fixed', 'value' => 750]);
        $loan = $this->approvedLoan(50000);

        $response = $this->patchJson("/api/loans/{$loan->id}/release", [
            'insurance_premium_percentage' => 1.5,
            'insurance_payment_type' => 'full',
        ]);

        $this->assertSame(422, $response->status(), $this->whatTheReleaseWithheld($loan->fresh()));
        $response->assertJsonPath('errors.insurance_premium_percentage.0', self::FROM_FEES_SETTINGS);
        $this->assertNothingReleased($loan);
    }

    public function test_the_release_preview_refuses_the_dialogs_premium_when_a_catalog_insurance_premium_applies(): void
    {
        Fee::create(['name' => 'Insurance Premium', 'type' => 'fixed', 'value' => 750]);
        $loan = $this->approvedLoan(50000);

        $response = $this->getJson("/api/loans/{$loan->id}/release-preview?insurance_premium_percentage=1.5");

        $this->assertSame(422, $response->status(), 'The preview quoted a second premium of ₱'
            .$response->json('data.insurance.premium_amount').' on top of the fee list, withholding ₱'
            .$response->json('data.total_deductions_after_insurance').' in all.');
        $response->assertJsonPath('errors.insurance_premium_percentage.0', self::FROM_FEES_SETTINGS);
    }

    public function test_the_release_preview_names_the_insurance_premium_the_deductions_already_carry(): void
    {
        $fee = Fee::create(['name' => 'Insurance Premium', 'type' => 'fixed', 'value' => 750]);
        $loan = $this->approvedLoan(50000);

        $data = $this->getJson("/api/loans/{$loan->id}/release-preview")->assertOk()->json('data');

        $this->assertNull($data['insurance']);
        $this->assertSame(
            ['name' => 'Insurance Premium', 'amount' => '750.00', 'fee_id' => $fee->id],
            $data['insurance_in_deductions'] ?? null,
            'The preview names no insurance premium for the Release dialog to show, though its fee list withholds one.',
        );
    }

    public function test_the_deductions_preview_names_a_premium_typed_on_the_application(): void
    {
        $loan = $this->approvedLoan(50000, [['name' => 'insurance premium', 'amount' => 750, 'type' => 'fixed']]);

        $this->getJson("/api/loans/{$loan->id}/deductions-preview")
            ->assertOk()
            ->assertJsonPath('data.insurance_in_deductions', ['name' => 'insurance premium', 'amount' => '750.00', 'fee_id' => null]);
    }

    /** The guard leaves a loan with no premium in its deductions as it was: the dialog's premium is the one taken. */
    public function test_a_loan_with_no_premium_in_its_deductions_still_takes_the_dialogs(): void
    {
        Fee::create(['name' => 'Credit Investigation Fee', 'type' => 'fixed', 'value' => 200]);
        $loan = $this->approvedLoan(50000);

        $this->getJson("/api/loans/{$loan->id}/deductions-preview")->assertOk()->assertJsonPath('data.insurance_in_deductions', null);
        $this->getJson("/api/loans/{$loan->id}/release-preview?insurance_premium_percentage=1.5")
            ->assertOk()
            ->assertJsonPath('data.insurance_in_deductions', null)
            ->assertJsonPath('data.insurance.premium_amount', '750.00');

        $this->patchJson("/api/loans/{$loan->id}/release", [
            'insurance_premium_percentage' => 1.5,
            'insurance_payment_type' => 'full',
        ])->assertOk();

        $this->assertSame(750_00, $this->lineOn($this->releaseJournal($loan->fresh()), '2040', 'credit'));
    }

    /** A blank or 0 percentage is no second premium: the release goes ahead with the one in the deductions. */
    public function test_a_zero_percentage_releases_with_the_premium_already_in_the_deductions(): void
    {
        Fee::create(['name' => 'Insurance Premium', 'type' => 'fixed', 'value' => 750]);
        $loan = $this->approvedLoan(50000);

        $this->patchJson("/api/loans/{$loan->id}/release", ['insurance_premium_percentage' => 0])->assertOk();

        $this->assertSame(750_00, $this->lineOn($this->releaseJournal($loan->fresh()), '2040', 'credit'));
        $this->assertNull($loan->fresh()->insurance_premium_amount);
    }

    public function test_a_release_refuses_the_dialogs_premium_when_the_application_already_carries_one(): void
    {
        $loan = $this->approvedLoan(50000, [['name' => 'Insurance Premium', 'amount' => 750, 'type' => 'fixed']]);

        $response = $this->patchJson("/api/loans/{$loan->id}/release", [
            'insurance_premium_percentage' => 1.5,
            'insurance_payment_type' => 'full',
        ]);

        $this->assertSame(422, $response->status(), $this->whatTheReleaseWithheld($loan->fresh()));
        $response->assertJsonPath(
            'errors.insurance_premium_percentage.0',
            "This loan's insurance premium of ₱750.00 is already in its deductions (Insurance Premium, from the application). Leave the percentage blank.",
        );
        $this->assertNothingReleased($loan);
    }

    /**
     * More than one premium in the deductions is refused at release and in
     * both previews, naming each ("one insurance premium per release"), and
     * the way out of an approved loan, which can't be edited any more. Staged
     * as a loan approved before create, submit and approval refused them:
     * approved with neither, then given both.
     *
     * @param  list<array{name: string, amount: int, type: string}>|null  $typed  deductions typed on the application
     * @param  array<string, int>  $fees  Settings fees, name => pesos (names are unique, so the second one is spelt differently)
     */
    #[DataProvider('twoPremiums')]
    public function test_deductions_carrying_two_premiums_are_refused_at_release_and_in_both_previews(?array $typed, array $fees, string $refusal): void
    {
        $loan = $this->approvedLoan(50000);

        if ($typed !== null) {
            $total = array_sum(array_column($typed, 'amount'));
            DB::table('loans')->where('id', $loan->id)->update([
                'deductions' => json_encode(array_map(fn (array $item): array => [...$item, 'original_value' => $item['amount']], $typed)),
                'total_deductions' => $total,
                'net_proceeds' => 50000 - $total,
            ]);
        }

        foreach ($fees as $name => $amount) {
            Fee::create(['name' => $name, 'type' => 'fixed', 'value' => $amount]);
        }

        $this->getJson("/api/loans/{$loan->id}/deductions-preview")
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', $refusal);
        $this->getJson("/api/loans/{$loan->id}/release-preview")
            ->assertUnprocessable()
            ->assertJsonPath('errors.deductions.0', $refusal);

        $response = $this->patchJson("/api/loans/{$loan->id}/release", []);

        $this->assertSame(422, $response->status(), $this->whatTheReleaseWithheld($loan->fresh()));
        $response->assertJsonPath('errors.deductions.0', $refusal);
        $this->assertNothingReleased($loan);
    }

    /** @return array<string, array{0: list<array{name: string, amount: int, type: string}>|null, 1: array<string, int>, 2: string}> */
    public static function twoPremiums(): array
    {
        $typed = fn (int $amount): array => ['name' => 'Insurance Premium', 'amount' => $amount, 'type' => 'fixed'];

        return [
            'a Settings fee and one typed on the application' => [
                [$typed(500)], ['Insurance Premium' => 750],
                "This loan's deductions carry two insurance premiums (₱500.00 from the application and ₱750.00 from Fees settings). Void this loan and create it again with one premium.",
            ],
            'two typed on the application' => [
                [$typed(750), $typed(500)], [],
                "This loan's deductions carry two insurance premiums (₱750.00 from the application and ₱500.00 from the application). Void this loan and create it again with one premium.",
            ],
            'two Settings fees' => [
                null, ['Insurance Premium' => 750, 'Insurance-Premium' => 300],
                "This loan's deductions carry two insurance premiums (₱750.00 from Fees settings and ₱300.00 from Fees settings). Keep only one in Settings → Fees.",
            ],
        ];
    }

    /** One premium alone, typed on the application, still releases: booked to 2040 once. */
    public function test_one_premium_typed_on_the_application_alone_still_releases(): void
    {
        $loan = $this->approvedLoan(50000, [['name' => 'Insurance Premium', 'amount' => 750, 'type' => 'fixed']]);

        $this->getJson("/api/loans/{$loan->id}/release-preview")
            ->assertOk()
            ->assertJsonPath('data.insurance_in_deductions', ['name' => 'Insurance Premium', 'amount' => '750.00', 'fee_id' => null]);
        $this->patchJson("/api/loans/{$loan->id}/release", [])->assertOk();

        $this->assertSame(750_00, $this->lineOn($this->releaseJournal($loan->fresh()), '2040', 'credit'));
    }

    /** Passed before the fix, and must keep passing: the catalog premium alone, booked and disclosed once. */
    public function test_a_catalog_insurance_premium_alone_is_booked_to_2040_and_disclosed_once(): void
    {
        Fee::create(['name' => 'Insurance Premium', 'type' => 'fixed', 'value' => 750]);
        $loan = $this->approvedLoan(50000);

        $this->patchJson("/api/loans/{$loan->id}/release", [])->assertOk();
        $loan->refresh();

        $this->assertSame(750_00, $this->lineOn($this->releaseJournal($loan), '2040', 'credit'));
        $this->assertEquals(
            [['name' => 'Insurance Premium', 'amount' => 750, 'deducted' => 750, 'owed' => 0]],
            app(DisclosureService::class)->generateDisclosure($loan)['non_finance_charges']['items'],
        );
    }

    /** What a release that went through withheld as insurance, for a failure message. */
    private function whatTheReleaseWithheld(Loan $loan): string
    {
        if ($loan->status !== 'released') {
            return "The release was refused, but not on the insurance percentage (loan status: {$loan->status}).";
        }

        $premiums = collect($loan->deductions)
            ->filter(fn (array $item): bool => $item['name'] === 'Insurance Premium')
            ->map(fn (array $item): string => number_format((float) $item['amount'], 2).(isset($item['fee_id']) ? ' (Fees settings)' : ' (application or dialog)'))
            ->values()->all();
        $disclosed = collect(app(DisclosureService::class)->generateDisclosure($loan)['non_finance_charges']['items'])
            ->map(fn (array $item): string => "{$item['name']} ₱".number_format($item['amount'], 2))
            ->implode(', ');

        return 'The release went through, withholding '.count($premiums).' insurance premiums ['.implode(', ', $premiums)
            .']; net proceeds ₱'.number_format((float) $loan->net_proceeds, 2)
            .'; the journal credits 2040 with ₱'.number_format($this->lineOn($this->releaseJournal($loan), '2040', 'credit') / 100, 2)
            ."; the disclosure's non-finance charges read: {$disclosed}.";
    }

    private function assertNothingReleased(Loan $loan): void
    {
        $loan->refresh();
        $this->assertSame('approved', $loan->status);
        $this->assertNull($loan->insurance_premium_amount);
        $this->assertSame(0, $loan->amortizationSchedules()->count());
    }

    private function releaseJournal(Loan $loan): AccountingJournal
    {
        return AccountingJournal::query()
            ->where('postable_type', $loan->getMorphClass())
            ->where('postable_id', $loan->getKey())
            ->where('source', 'loan_release')
            ->firstOrFail();
    }

    private function lineOn(AccountingJournal $journal, string $code, string $side): int
    {
        return (int) $journal->lines()->where('accounting_account_id', $this->account($code))->sum($side);
    }

    /**
     * @param  list<array{name: string, amount: float|int, type: string}>|null  $deductions
     */
    private function approvedLoan(float $principal, ?array $deductions = null): Loan
    {
        $product = LoanProduct::factory()->create([
            'interest_rate' => 3.0,
            'interest_method' => 'straight',
            'term' => 6,
            'frequency' => 'monthly',
            'processing_fee' => 0,
            'service_fee' => 0,
            'notarial_fee' => 0,
            'min_amount' => 0,
        ]);

        $service = app(LoanService::class);
        $loan = $service->createLoan(array_filter([
            'borrower_id' => Borrower::factory()->create(['branch_id' => $this->branch->id])->id,
            'loan_product_id' => $product->id,
            'principal_amount' => $principal,
            'start_date' => now()->toDateString(),
            'deductions' => $deductions,
        ], fn (mixed $value): bool => $value !== null), $this->admin);

        $service->submitForReview($loan);
        $service->approve($loan->fresh(), $this->admin, 'ok');

        return $loan->fresh();
    }
}
