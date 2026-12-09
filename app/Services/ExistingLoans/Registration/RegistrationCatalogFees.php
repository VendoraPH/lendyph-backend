<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\Loan;
use App\Services\Accounting\PostingRules;
use App\Services\LoanReleaseFeeService;
use App\Services\LoanService;
use Illuminate\Validation\ValidationException;

/**
 * Step 3's catalog fees (plan §3.6): the Settings → Fees rules that apply to
 * the loan's product and terms, each worked out by the server from the
 * loan's own figures, exactly as a release would charge it
 * (LoanReleaseFeeService::itemsFor(), formula fees included).
 *
 * Classification only: a picked fee is recorded as the deduction it was and
 * typed by the release's own rules (PostingRules::deductionItemRole(): its
 * name's type, else a tax's payable, else the catalog fee role), so the
 * disclosure reads it as a release would. Nothing is posted.
 */
final class RegistrationCatalogFees
{
    /** @var array<string, string> the release's role => step 3's type */
    private const TYPE_OF_ROLE = [
        'processing_fee_income' => 'processing_fee',
        'service_fee_income' => 'service_fee',
        'notarial_fees_payable' => 'notarial_fee',
        'insurance_premium_payable' => 'insurance_premium',
        'share_capital' => 'share_capital',
        PostingRules::DOCUMENTARY_STAMP_TAX_ROLE => 'tax',
        PostingRules::WITHHOLDING_TAX_ROLE => 'tax',
        PostingRules::OTHER_TAXES_ROLE => 'tax',
    ];

    /** @var array<string, string> */
    private const CALCULATION_WORDS = [
        'fixed' => 'Fixed amount',
        'percentage' => 'Percentage of the loan amount',
        'formula' => 'Formula',
    ];

    public const NOT_APPLICABLE = 'This fee from Settings → Fees doesn\'t apply to this loan\'s product or terms.';

    public const NO_LONGER_APPLIES = 'The fee %s from Settings → Fees no longer applies to this loan\'s product or terms. Open the Fees step and save it again.';

    public function __construct(private readonly LoanReleaseFeeService $fees) {}

    /**
     * The catalog fees a release of `$stub` would charge, by fee id.
     *
     * @param  Loan  $stub  RegistrationPlanner's unsaved loan, after engineRows() set its maturity date
     * @return array<int, array{fee_id: int, name: string, type: string, amount: int, calculation: string, calculation_label: string}>
     *
     * @throws ValidationException on `fees` when a formula can't be worked out on these figures
     */
    public function applicable(Loan $stub): array
    {
        $applicable = [];

        foreach ($this->fees->itemsFor($stub) as $item) {
            $id = (int) $item[LoanReleaseFeeService::ITEM_FEE_KEY];
            $calculation = (string) $item['type'];

            $applicable[$id] = [
                'fee_id' => $id,
                'name' => (string) $item['name'],
                'type' => self::typeOf((string) $item['name']),
                'amount' => LoanService::toCentavos((float) $item['amount']),
                'calculation' => $calculation,
                'calculation_label' => self::CALCULATION_WORDS[$calculation] ?? $calculation,
            ];
        }

        return $applicable;
    }

    /** Step 3's type for a catalog fee named `$name`, by the release's classification. */
    public static function typeOf(string $name): string
    {
        $role = PostingRules::deductionItemRole($name, true);

        return self::TYPE_OF_ROLE[$role] ?? 'other';
    }
}
