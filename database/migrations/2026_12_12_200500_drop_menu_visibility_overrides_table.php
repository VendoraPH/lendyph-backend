<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vendora Settings Link, contract §8: Settings → Menu Visibility leaves the
 * site, and its administrator override with it. Its table held only open
 * overrides (15 minutes each, per sign-in), so nothing of record is lost; every
 * override try stays in the audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('menu_visibility_overrides');
    }

    public function down(): void
    {
        if (Schema::hasTable('menu_visibility_overrides')) {
            return;
        }

        Schema::create('menu_visibility_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('personal_access_token_id')->unique()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }
};
