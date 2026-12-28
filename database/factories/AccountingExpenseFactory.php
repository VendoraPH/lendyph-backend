<?php

namespace Database\Factories;

use App\Models\AccountingAccount;
use App\Models\AccountingExpense;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Expense rows for the tests that are about the LIST, not about the posting.
 *
 * Deliberately writes no journal. Every real write path goes through
 * ExpenseRecorder, which posts one in the same transaction; a factory that
 * posted too would make a 150-row pagination fixture into 150 journal entries
 * and would be testing the poster for the third time. The tests that care about
 * the journal — which is most of them — build their expenses through the API.
 *
 * What an owed expense has paid is counted from its payments
 * (AccountingExpense::paidAmount()), so an owed row created with an
 * `amount_paid` above zero gets one payment for it, from Cash on Hand and with
 * no journal, as the factory posts none: a payment with no journal counts.
 *
 * Amounts are INTEGER CENTAVOS.
 */
class AccountingExpenseFactory extends Factory
{
    protected $model = AccountingExpense::class;

    public function configure(): static
    {
        return $this->afterCreating(function (AccountingExpense $expense): void {
            if ($expense->payment_account_id !== null || $expense->amount_paid <= 0) {
                return;
            }

            $expense->payments()->create([
                'date' => $expense->date->toDateString(),
                'amount' => $expense->amount_paid,
                'payment_account_id' => AccountingAccount::query()->where('code', '1010')->value('id'),
            ]);
        });
    }

    public function definition(): array
    {
        return [
            'date' => '2026-09-18',
            'payee' => $this->faker->company(),
            'expense_account_id' => AccountingAccount::query()->where('code', '5030')->value('id'),
            'amount' => 1500050,
            'amount_paid' => 0,
            'payment_account_id' => null,
            'branch_id' => null,
            'reference' => null,
            'description' => null,
            'due_date' => null,
            'settlement_status' => 'unpaid',
            'journal_id' => null,
        ];
    }

    /** Settled in full, by one payment (see configure()). */
    public function paid(): static
    {
        return $this->state(fn (array $attributes): array => [
            'amount_paid' => $attributes['amount'],
            'settlement_status' => 'paid',
        ]);
    }

    public function partiallyPaid(): static
    {
        return $this->state(fn (array $attributes): array => [
            'amount_paid' => intdiv((int) $attributes['amount'], 2),
            'settlement_status' => 'partially_paid',
        ]);
    }

    /** Owed, with a due date already behind us. */
    public function overdue(): static
    {
        return $this->state(['due_date' => '2020-01-01', 'settlement_status' => 'unpaid']);
    }

    /** Prepared and not recorded yet: in no figure. */
    public function draft(): static
    {
        return $this->state(['state' => 'draft']);
    }

    /** Kept for the record; the opening balances already hold it. */
    public function inOpeningBalances(): static
    {
        return $this->state(['state' => 'in_opening_balances']);
    }

    /** Taken back without a journal. */
    public function voided(): static
    {
        return $this->state(['voided_at' => '2026-10-01 09:00:00', 'void_reason' => 'Entered twice']);
    }
}
