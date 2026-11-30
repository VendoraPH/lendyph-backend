<?php

use App\Services\Portal\EcommConsentMove;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * The consent to electronic notices belongs to the member, portal or not
 * (2026-11-30): `borrowers.ecomm_consent_at` (null: opted out, the default)
 * becomes the one source, EcommConsentMove copies each portal account's
 * consent to its member with a system audit row, then the portal column
 * goes. `php artisan portal:move-ecomm-consent --dry-run` previews the copy
 * before this runs. Old audit rows stay as they are.
 *
 * down() puts the portal column back and copies the members who have a portal
 * account back to it. It refuses while any member without a portal account
 * holds a consent, which would have nowhere to go and would be lost
 * unrecorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('borrowers', 'ecomm_consent_at')) {
            Schema::table('borrowers', function (Blueprint $table): void {
                $table->timestamp('ecomm_consent_at')->nullable();
            });
        }

        $result = app(EcommConsentMove::class)->run(false);
        $summary = sprintf('Consent to electronic notices: %d moved to the member, %d left as they are', count($result['moved']), count($result['kept']));
        Log::info($summary, $result);

        if (Schema::hasColumn('portal_users', 'ecomm_consent_at')) {
            Schema::table('portal_users', function (Blueprint $table): void {
                $table->dropColumn('ecomm_consent_at');
            });
        }

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln(PHP_EOL."  {$summary}");
        }
    }

    public function down(): void
    {
        $stranded = DB::table('borrowers')
            ->whereNotNull('ecomm_consent_at')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('portal_users')->whereColumn('portal_users.borrower_id', 'borrowers.id'))
            ->count();

        if ($stranded > 0) {
            throw new RuntimeException("{$stranded} member(s) without a portal account hold a consent to electronic notices; rolling back would lose it. Record their withdrawal or keep this migration.");
        }

        if (! Schema::hasColumn('portal_users', 'ecomm_consent_at')) {
            Schema::table('portal_users', function (Blueprint $table): void {
                $table->timestamp('ecomm_consent_at')->nullable();
            });
        }

        DB::table('portal_users')
            ->join('borrowers', 'borrowers.id', '=', 'portal_users.borrower_id')
            ->whereNotNull('borrowers.ecomm_consent_at')
            ->update(['portal_users.ecomm_consent_at' => DB::raw('borrowers.ecomm_consent_at')]);

        Schema::table('borrowers', function (Blueprint $table): void {
            $table->dropColumn('ecomm_consent_at');
        });
    }
};
