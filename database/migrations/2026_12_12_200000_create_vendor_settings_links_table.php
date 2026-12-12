<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Vendora Link → Settings Link (notes/vendora-crm/settings-contracts.md
 * §2): one row per deployment (id 1), the site's own switch for the CRM's
 * settings channel and its optional allow-list. Off until the site's Super
 * Admin turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_settings_links', function (Blueprint $table) {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->json('allowed_ips')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_settings_links');
    }
};
