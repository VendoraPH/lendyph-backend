<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Runtime feature switches (contract §1, feature.*): a feature is on when its
 * deploy ceiling AND its switch are on. A key with no row reads as on, so this
 * table starts empty and the release changes nothing until someone switches a
 * feature off (App\Services\Modules\FeatureSwitches).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_switches', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->boolean('enabled');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_switches');
    }
};
