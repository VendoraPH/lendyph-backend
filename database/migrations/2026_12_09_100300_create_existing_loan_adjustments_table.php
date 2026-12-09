<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reconciliation adjustments (plan §2.5, §3.4): where the cooperative's
 * record and the engine's replay differ on a component, a holder of
 * `existing_loans:reconcile` documents the difference with a reason and an
 * attached document, and the registered loan opens at the record's figure.
 * One per component per registration. Editable while the registration is a
 * draft; frozen once it is registered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('existing_loan_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->constrained('existing_loan_registrations')->restrictOnDelete();
            $table->enum('component', ['principal', 'interest', 'penalty', 'insurance']);
            $table->decimal('computed', 15, 2);
            $table->decimal('recorded', 15, 2);
            $table->decimal('difference', 15, 2);
            $table->string('reason', 500);
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['registration_id', 'component']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('existing_loan_adjustments');
    }
};
