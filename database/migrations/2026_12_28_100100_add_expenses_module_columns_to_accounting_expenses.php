<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Expenses module's columns. Additive: every expense recorded before reads
 * `state = posted`, the column's default, and nothing else on it changes.
 *
 * - `state`: `posted` has its journal; `draft` isn't recorded yet and counts
 *   in no figure; `in_opening_balances` is kept for the record, with no journal
 *   of its own because the opening balances already hold it.
 * - `voided_at`, `voided_by` and `void_reason` take back a row that has no
 *   journal. One with a journal is reversed instead, never voided.
 * - `expense_account_id` may be empty on a draft only, held by a CHECK.
 */
return new class extends Migration
{
    private const ACCOUNT_CHECK = 'accounting_expenses_account_unless_draft_chk';

    public function up(): void
    {
        Schema::table('accounting_expenses', function (Blueprint $table) {
            $table->enum('state', ['posted', 'draft', 'in_opening_balances'])->default('posted')->after('id');
            $table->string('title', 160)->nullable()->after('date');
            $table->foreignId('category_id')->nullable()->after('payee')
                ->constrained('accounting_expense_categories')->restrictOnDelete();
            $table->string('payment_reference', 64)->nullable()->after('reference');
            $table->timestamp('voided_at')->nullable()->after('created_by');
            $table->foreignId('voided_by')->nullable()->after('voided_at')->constrained('users')->nullOnDelete();
            $table->string('void_reason', 300)->nullable()->after('voided_by');
            $table->unsignedBigInteger('expense_account_id')->nullable()->change();
        });

        DB::statement(sprintf(
            "alter table `accounting_expenses` add constraint `%s` check (`state` = 'draft' or `expense_account_id` is not null)",
            self::ACCOUNT_CHECK,
        ));

        Schema::table('accounting_expense_payments', function (Blueprint $table) {
            $table->string('reference', 64)->nullable()->after('payment_account_id');
        });
    }

    /**
     * Refused while a row is a draft, in the opening balances or voided: with
     * these columns gone each would count as an ordinary expense.
     */
    public function down(): void
    {
        $rows = DB::table('accounting_expenses')
            ->where(fn ($query) => $query->where('state', '<>', 'posted')->orWhereNotNull('voided_at'))
            ->count();

        if ($rows > 0) {
            throw new RuntimeException(
                "Cannot remove the Expenses module's columns: {$rows} expense(s) are drafts, in the opening balances or voided, and would count as recorded expenses.",
            );
        }

        Schema::table('accounting_expense_payments', function (Blueprint $table) {
            $table->dropColumn('reference');
        });

        DB::statement(sprintf('alter table `accounting_expenses` drop check `%s`', self::ACCOUNT_CHECK));

        Schema::table('accounting_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['state', 'title', 'payment_reference', 'voided_at', 'void_reason']);
            $table->unsignedBigInteger('expense_account_id')->nullable(false)->change();
        });
    }
};
