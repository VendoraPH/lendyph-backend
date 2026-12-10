<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The usage feed's tokens (CRM sales wave S4, S4-L7), on the receipt share
 * link model: 32 random bytes behind `vu_`, shown once, stored only as their
 * SHA-256. At most one is active (not revoked); issuing a new one revokes the
 * old in the same step. `prefix` ("vu_ab12") lets the settings page tell
 * tokens apart without holding them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_usage_tokens', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->string('prefix', 16);
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('issued_at');
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_usage_tokens');
    }
};
