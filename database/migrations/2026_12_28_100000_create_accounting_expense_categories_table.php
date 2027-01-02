<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The names expenses are filed under, each linked to the expense account it
 * posts to. An expense keeps its own `expense_account_id`, so moving a
 * category to another account never moves an expense already recorded.
 *
 * No category is written here: the table starts empty on every site.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();

            // Null while the category needs an account. Restricted, like every
            // other reference to an account.
            $table->foreignId('expense_account_id')->nullable()->constrained('accounting_accounts')->restrictOnDelete();

            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_expense_categories');
    }
};
