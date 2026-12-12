<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CRM task LLMP-1 review: starts the LN- series row in `loan_number_sequences`
 * at the highest LN- loan account number on file, by value (LN-1000000 is
 * above LN-999999), so a release never has to read every LN- row under a lock
 * to start it (App\Services\LoanAccountNumbers).
 *
 * Writes one counter row and changes no loan, so there is nothing to preview
 * or audit. Runs only while the row is missing, so running it again changes
 * nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('loan_number_sequences')->where('prefix', 'LN')->exists()) {
            return;
        }

        $highest = 0;

        foreach (DB::table('loans')->where('loan_account_number', 'like', 'LN-%')->pluck('loan_account_number') as $value) {
            if (preg_match('/^LN-(\d{1,15})$/i', trim((string) $value), $parts) === 1) {
                $highest = max($highest, (int) $parts[1]);
            }
        }

        DB::table('loan_number_sequences')->insert(['prefix' => 'LN', 'last_number' => $highest]);
    }

    public function down(): void
    {
        DB::table('loan_number_sequences')->where('prefix', 'LN')->delete();
    }
};
