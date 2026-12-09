<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a loan entered Lendy (plan §2.1, D1): `application` (the loan form, the
 * default), `csv_import` (the Data Import loans file and the Add Existing Loan
 * quick entry, which writes the same record) or `existing_loan` (the
 * Existing Loans Registration wizard). With when it was entered, by whom, and
 * the registration it came from.
 *
 * The column starts as `application` on every row; the backfill
 * (2026_12_09_100600, `loans:backfill-registration-source`) marks the loans
 * already imported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->enum('registration_source', ['application', 'csv_import', 'existing_loan'])
                ->default('application')
                ->after('imported_arrears_baseline');
            $table->dateTime('registered_at')->nullable()->after('registration_source');
            $table->foreignId('registered_by')->nullable()->after('registered_at')->constrained('users')->nullOnDelete();
            $table->foreignId('registration_id')->nullable()->unique()->after('registered_by')
                ->constrained('existing_loan_registrations')->restrictOnDelete();

            $table->index('registration_source');
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropForeign(['registration_id']);
            $table->dropForeign(['registered_by']);
            $table->dropIndex(['registration_source']);
            $table->dropUnique(['registration_id']);
            $table->dropColumn(['registration_source', 'registered_at', 'registered_by', 'registration_id']);
        });
    }
};
