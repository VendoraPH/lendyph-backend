<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Vendora Billing Link (CRM sales wave S4): one row per deployment
 * (VendorUsageSetting::current(), made the first time it is read).
 *
 * - `enabled` is the site's own feed switch and `amounts_shared` adds each
 *   loan's principal to the feed; both start off (S4-L5, S4-L12).
 * - `allowed_ips` is the optional allow-list (S4-L8), empty by default.
 * - `hmac_secret` keys each event's `ref` (S4-L4) and the Ed25519 pair signs
 *   the monthly CSV (S4-L11). Both are made once, when the feed is first
 *   turned on or the first token is issued, and never rotated. The two
 *   secrets are kept with the `encrypted` cast; the public key is plain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_usage_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->boolean('amounts_shared')->default(false);
            $table->json('allowed_ips')->nullable();
            $table->text('hmac_secret')->nullable();
            $table->text('signing_secret_key')->nullable();
            $table->string('signing_public_key', 64)->nullable();
            $table->dateTime('first_enabled_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_usage_settings');
    }
};
