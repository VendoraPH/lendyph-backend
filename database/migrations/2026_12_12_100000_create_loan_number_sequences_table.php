<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CRM task LLMP-1: `loan_number_sequences`, one row per loan numbering series,
 * holding the last number given in it. Its one series is `EXST`, the number an
 * existing loan gets when it is registered (App\Services\ExistingLoans\
 * ExistingLoanNumbers). The unique index on `prefix` is what keeps two first
 * registrations from both starting the series. No timestamps: the numbered
 * loan keeps its own.
 *
 * Adds a table only: no row is written or changed (decision D7, no backfill),
 * so there is nothing to preview or audit. The series row is created by the
 * first registration, seeded above any EXST- number already on file. Runs
 * only when missing, so running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('loan_number_sequences')) {
            return;
        }

        Schema::create('loan_number_sequences', function (Blueprint $table): void {
            $table->id();
            $table->string('prefix', 10)->unique();
            $table->unsignedBigInteger('last_number')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_number_sequences');
    }
};
