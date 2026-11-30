<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The provider's own word for a message (Semaphore's "queued" or "pending";
 * "logged" for the log driver), beside its message id (`provider_reference`).
 * New column, nothing to backfill: earlier rows stay empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_messages', function (Blueprint $table) {
            $table->string('provider_status', 32)->nullable()->after('provider_reference');
        });
    }

    public function down(): void
    {
        Schema::table('reminder_messages', function (Blueprint $table) {
            $table->dropColumn('provider_status');
        });
    }
};
