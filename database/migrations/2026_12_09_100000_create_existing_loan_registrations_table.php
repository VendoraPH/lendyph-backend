<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Existing Loans Registration wizard's drafts (plan §2.2): one row per
 * wizard, holding steps 1–6 as entered (`payload`) until Confirm & Save. A
 * draft is never a `loans` row, so it never reaches a loan list, report,
 * score or bill. Registered rows are frozen; discarded ones stay for the
 * audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('existing_loan_registrations', function (Blueprint $table) {
            $table->id();
            $table->enum('status', ['draft', 'registered', 'discarded'])->default('draft');
            // The member's branch: the loan's branch, and the scope the draft
            // is read in. Null until the member step is saved.
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('borrower_id')->nullable()->constrained('borrowers')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('payload')->nullable();
            // The release engine's schedule before any adjustment.
            $table->json('original_schedule')->nullable();
            $table->date('as_of_date')->nullable();
            // The replay's figures the user compared with their record (§3.4).
            $table->json('confirmed_figures')->nullable();
            $table->json('recorded_figures')->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('loan_id')->nullable()->unique()->constrained('loans')->restrictOnDelete();
            // Step 7's answer: whether the loan's balance is already in the
            // finalised opening balances (D4). Null when not asked.
            $table->boolean('in_opening_balances')->nullable();
            $table->dateTime('registered_at')->nullable();
            $table->dateTime('discarded_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'updated_at']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('existing_loan_registrations');
    }
};
