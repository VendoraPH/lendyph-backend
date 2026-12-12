<?php

namespace App\Services\ExistingLoans\Registration;

use App\Models\Loan;
use App\Services\CsvImport\ImportedLoanWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes a registered existing loan and its schedule (plan §5, "Activation"),
 * inside the caller's transaction. Used twice per registration: by the replay
 * (RegistrationReplay), whose transaction is rolled back, and by the
 * registration itself, which then lays the replay's figures on the rows. The
 * same plan writes the same rows both times.
 *
 * Like ImportedLoanWriter, the loan carries `imported_arrears_baseline` = the
 * as-of date, so every imported-loan rule applies: no penalty or default count
 * before the as-of date, and no Lendy payment dated on or before it. Its
 * `external_loan_no` is the previous loan no., when one was given, and its
 * `loan_account_number` the EXST- number the registration was given
 * (ExistingLoanNumbers, CRM task LLMP-1). The replay's rolled-back write
 * carries none, so a replay never uses a number.
 *
 * Writes only the loan and its schedule: no repayments, journals, approval
 * steps, notifications, co-makers or collateral (RegistrationSecurity's).
 */
final class RegisteredLoanWriter
{
    public function write(RegistrationPlan $plan, int $registrationId, int $userId, Carbon $registeredAt, ?string $loanAccountNumber = null): Loan
    {
        $previousLoanNo = trim((string) ($plan->details['external_loan_no'] ?? ''));

        $principal = $plan->principalCentavos();
        $deducted = $plan->deductedCentavos();
        $premium = $plan->premiumCentavos();
        $unpaidPremium = $plan->unpaidPremiumCentavos();
        $lastDue = (string) $plan->rows[array_key_last($plan->rows)]['due_date'];
        $stub = $plan->stub;

        $loan = Loan::create([
            'loan_account_number' => $loanAccountNumber,
            'external_loan_no' => $previousLoanNo === '' ? null : $previousLoanNo,
            'imported_arrears_baseline' => $plan->asOf,
            'borrower_id' => $plan->borrowerId,
            'loan_product_id' => $plan->product->id,
            'branch_id' => $plan->branchId,
            'interest_rate' => (string) $plan->details['interest_rate'],
            'interest_rate_frequency' => $stub->interest_rate_frequency,
            'interest_method' => $stub->interest_method,
            'term' => (int) $plan->details['term'],
            'term_unit' => $stub->term_unit,
            'frequency' => (string) $plan->details['frequency'],
            'principal_amount' => ImportedLoanWriter::pesos($principal),
            'purpose' => $plan->details['purpose'] ?? null,
            'account_officer_id' => $plan->details['account_officer_id'] ?? null,
            'start_date' => $plan->releaseDate(),
            'maturity_date' => $lastDue,
            'deductions' => array_values(array_map(
                static fn (array $fee): array => [
                    'name' => $fee['name'],
                    'amount' => ImportedLoanWriter::pesos($fee['amount']),
                    'type' => 'fixed',
                    'original_value' => ImportedLoanWriter::pesos($fee['amount']),
                ],
                array_filter($plan->fees, static fn (array $fee): bool => $fee['status'] === 'deducted'),
            )),
            'total_deductions' => ImportedLoanWriter::pesos($deducted),
            'net_proceeds' => ImportedLoanWriter::pesos($principal - $deducted),
            'scb_amount' => ImportedLoanWriter::pesos($plan->scbCentavos),
            'penalty_rate' => $stub->penalty_rate,
            'penalty_config_id' => $stub->penalty_config_id,
            'penalty_config_name' => $stub->penalty_config_name,
            'penalty_brackets' => $stub->penalty_brackets,
            'grace_period_days' => $stub->grace_period_days,
            // The premium's settlement (D8): an unpaid premium is the existing
            // interest-free amount owed, collected first by Record Payment.
            'insurance_premium_amount' => $premium > 0 ? ImportedLoanWriter::pesos($premium) : null,
            'insurance_payment_type' => $premium > 0 ? ($unpaidPremium > 0 ? 'partial' : 'full') : null,
            'insurance_partial_amount' => $unpaidPremium > 0 ? ImportedLoanWriter::pesos($premium - $unpaidPremium) : null,
            'insurance_remaining_balance' => ImportedLoanWriter::pesos($unpaidPremium),
            /*
             * `ongoing` at once, as an imported loan is. A Loan::create(), so
             * it holds no collateral when it becomes active; step 2's is
             * pledged after it, under the registrar's collateral locks and
             * CollateralPledgeGuard (CollateralIntegrityGuardsTest).
             */
            'status' => 'ongoing',
            // The money went out on the historical date; no user of Lendy released it.
            'released_at' => Carbon::parse($plan->releaseDate())->startOfDay(),
            'created_by' => $userId,
            'schedule_rounding' => Loan::SCHEDULE_ROUNDING_EXACT,
            'registration_source' => Loan::REGISTRATION_SOURCE_EXISTING_LOAN,
            'registered_at' => $registeredAt,
            'registered_by' => $userId,
            'registration_id' => $registrationId,
        ]);

        // The day its due dates keep, for every later rebuild (ScheduleAnchor).
        $loan->forceFill(['schedule_anchor_day' => $plan->anchorDay()])->saveQuietly();

        $now = now();
        $balance = $principal;
        $rows = [];

        foreach ($plan->rows as $row) {
            $balance -= $row['principal_due'];

            $rows[] = [
                'loan_id' => $loan->id,
                'period_number' => $row['period_number'],
                'due_date' => $row['due_date'],
                'principal_due' => ImportedLoanWriter::pesos($row['principal_due']),
                'interest_due' => ImportedLoanWriter::pesos($row['interest_due']),
                'total_due' => ImportedLoanWriter::pesos($row['principal_due'] + $row['interest_due']),
                'remaining_balance' => ImportedLoanWriter::pesos(max(0, $balance)),
                'status' => 'pending',
                'principal_paid' => '0.00',
                'interest_paid' => '0.00',
                'penalty_amount' => '0.00',
                'penalty_paid' => '0.00',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('amortization_schedules')->insert($chunk);
        }

        return $loan;
    }
}
