<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A name expenses are filed under, with the expense account it posts to.
 *
 * The account is only what a new expense starts from: each expense keeps its
 * own `expense_account_id`, so relinking a category moves nothing recorded
 * before. Without an account it can be used on a draft only.
 *
 * @property int $id
 * @property string $name
 * @property int|null $expense_account_id
 * @property bool $is_active
 * @property int $sort_order
 * @property int|null $created_by
 */
class AccountingExpenseCategory extends Model
{
    use Auditable, HasFactory;

    protected $table = 'accounting_expense_categories';

    protected $fillable = [
        'name',
        'expense_account_id',
        'is_active',
        'sort_order',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expense_account_id' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingAccount::class, 'expense_account_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(AccountingExpense::class, 'category_id');
    }

    /** The order lists show them in: `sort_order`, then name, then id. */
    public function scopeInOrder(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name')->orderBy('id');
    }
}
