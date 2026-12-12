<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The settings channel's Idempotency-Keys (contract §2): per token, the
 * request's hash and the answer it got, so a resend with the same key and body
 * gets the first answer again and the same key with another body is refused.
 * Only applied changes keep their key, as the savings keys do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_settings_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('token_id')->constrained('vendor_settings_tokens')->cascadeOnDelete();
            $table->string('key', 64);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->unique(['token_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_settings_idempotency_keys');
    }
};
