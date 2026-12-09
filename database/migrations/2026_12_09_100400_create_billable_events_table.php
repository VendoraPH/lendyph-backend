<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The deployment's usage ledger for Vendora's CRM (plan §2.6, §4, D6, D7):
 * append-only, billing metadata only (no names, member codes, amounts lent or
 * contacts). An `existing_loan_registration` per registered existing loan (the
 * wizard and the quick entry) and a `loan_release` per first release in Lendy,
 * from the ship date with no backfill. A void appends a linked reversal
 * (`entry` = `reversal`, `reverses_event_id`), never an edit or a delete.
 *
 * Unique (`event_type`, `loan_id`, `entry`): one charge and at most one
 * reversal per loan and type, so a repeat can't be written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billable_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->enum('event_type', ['existing_loan_registration', 'loan_release']);
            $table->enum('entry', ['charge', 'reversal'])->default('charge');
            // How the event arose: `wizard` or `quick_entry` for a
            // registration, `release` for a release.
            $table->string('channel', 30);
            $table->foreignId('loan_id')->constrained('loans')->restrictOnDelete();
            $table->string('loan_display_number', 50)->nullable();
            // A release of a restructure names the loan it replaced, for the
            // CRM to price per its contract.
            $table->foreignId('restructured_from_loan_id')->nullable()->constrained('loans')->restrictOnDelete();
            $table->dateTime('occurred_at');
            $table->char('billing_period', 7);
            $table->integer('list_amount_centavos')->default(0);
            $table->char('currency', 3)->default('PHP');
            $table->foreignId('reverses_event_id')->nullable()->unique()->constrained('billable_events')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['event_type', 'loan_id', 'entry']);
            $table->index(['billing_period', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billable_events');
    }
};
