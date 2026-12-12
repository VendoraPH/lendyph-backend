<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM's settings tokens (`vs_`, contract §2): only each token's SHA-256
 * and its hint ("vs_…abcd") are kept, so a token is shown once, when it is
 * issued. At most one is active (not revoked): issuing revokes the earlier one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_settings_tokens', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->string('hint', 16);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_settings_tokens');
    }
};
