<?php

namespace Database\Factories;

use App\Models\AccountingAccount;
use App\Models\AccountingExpenseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An active category linked to 5030, as AccountingExpenseFactory's expenses are.
 *
 * @extends Factory<AccountingExpenseCategory>
 */
class AccountingExpenseCategoryFactory extends Factory
{
    protected $model = AccountingExpenseCategory::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->words(3, true),
            'expense_account_id' => AccountingAccount::query()->where('code', '5030')->value('id'),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function needsAnAccount(): static
    {
        return $this->state(['expense_account_id' => null]);
    }

    public function retired(): static
    {
        return $this->state(['is_active' => false]);
    }
}
