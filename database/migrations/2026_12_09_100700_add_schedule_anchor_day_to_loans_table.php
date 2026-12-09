<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The day of the month a loan's calendar-month due dates fall on, when it
 * isn't its start date's day (ScheduleAnchor). Set only for loans registered
 * through the Existing Loans wizard: the day of its registered schedule's
 * first due date (plan §3.1); NULL everywhere else, which keeps every other loan on its
 * start day exactly as before. No backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->unsignedTinyInteger('schedule_anchor_day')->nullable()->after('registration_id');
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('schedule_anchor_day');
        });
    }
};
