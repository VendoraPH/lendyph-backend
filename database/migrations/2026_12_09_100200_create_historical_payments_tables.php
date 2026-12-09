<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A registered existing loan's past receipts and penalties (plan §2.3, §2.4,
 * D2): money from the cooperative's old books, kept out of `repayments` so no
 * cash, collection or income figure can count it. Each payment's parts come
 * from the release engine's replay, never typed. Append-only: written once at
 * registration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historical_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('loans')->restrictOnDelete();
            $table->foreignId('registration_id')->constrained('existing_loan_registrations')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->date('payment_date');
            $table->decimal('amount', 15, 2);
            $table->string('method', 30);
            $table->string('reference_number', 100)->nullable();
            $table->string('remarks', 500)->nullable();
            $table->decimal('principal_applied', 15, 2)->default(0);
            $table->decimal('interest_applied', 15, 2)->default(0);
            $table->decimal('penalty_applied', 15, 2)->default(0);
            $table->decimal('insurance_applied', 15, 2)->default(0);
            $table->decimal('overpayment', 15, 2)->default(0);
            $table->json('allocations');
            $table->timestamp('created_at')->nullable();

            $table->unique(['loan_id', 'sequence']);
            $table->index(['loan_id', 'payment_date']);
        });

        Schema::create('historical_penalty_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('loans')->restrictOnDelete();
            $table->foreignId('registration_id')->constrained('existing_loan_registrations')->restrictOnDelete();
            $table->unsignedInteger('period_number');
            $table->date('charged_on');
            $table->decimal('amount', 15, 2);
            $table->string('remarks', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['loan_id', 'period_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historical_penalty_charges');
        Schema::dropIfExists('historical_payments');
    }
};
