<?php

use App\Services\Cda\MediationDeadlineCorrection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * CDA mediation and conciliation reports are due 15 days after each half,
 * not 30: MC No. 2013-20 §15 and the Revised IRR of RA 9520, Rule 7
 * §4.3.3(d). The column's default becomes 15, then
 * MediationDeadlineCorrection::run() moves the setting from the old default
 * and the open mediation reports still on the old date, each audited as a
 * system change; `php artisan cda:mediation-deadline --dry-run` lists on a
 * database exactly what this will change there. A second run changes nothing.
 *
 * down() puts the column default back only: a moved deadline is not moved
 * back, since 30 days was the wrong rule. Audit rows are never removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cda_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('mediation_deadline_days')->default(MediationDeadlineCorrection::NEW_DAYS)->change();
        });

        $result = app(MediationDeadlineCorrection::class)->run(false);
        $summary = sprintf(
            'CDA mediation deadline: setting %s; %d report(s) moved to 15 days after the half, %d left as they are',
            $result['setting']['changed'] ? 'moved from 30 to 15 days' : "left at {$result['setting']['from']} days",
            count($result['moved']),
            count($result['kept']),
        );

        Log::info($summary, $result);

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln(PHP_EOL."  {$summary}");
        }
    }

    public function down(): void
    {
        Schema::table('cda_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('mediation_deadline_days')->default(MediationDeadlineCorrection::OLD_DAYS)->change();
        });
    }
};
