<?php

namespace App\Console\Commands;

use App\Services\Cda\MediationDeadlineCorrection;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('cda:mediation-deadline {--dry-run : Show what would change without writing}')]
#[Description('Move CDA mediation reports to 15 days after each half (MC No. 2013-20 §15): the setting and the open reports, each audited as a system change')]
class CorrectMediationDeadline extends Command
{
    public function handle(MediationDeadlineCorrection $correction): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $correction->run($dryRun);
        $setting = $result['setting'];

        $this->line(match (true) {
            $setting['changed'] => sprintf('  Setting: %s from %d to %d days', $dryRun ? 'would move' : 'moved', $setting['from'], $setting['to']),
            $setting['reason'] !== null => "  Setting: left at {$setting['from']} days ({$setting['reason']})",
            default => "  Setting: already {$setting['from']} days",
        });

        foreach ($result['moved'] as $move) {
            $this->line(sprintf(
                '  Report #%d (%d %s): %s from %s to %s',
                $move['report_id'],
                $move['year'],
                strtoupper($move['part']),
                $dryRun ? 'would move' : 'moved',
                $move['from'],
                $move['to'],
            ));
        }

        foreach ($result['kept'] as $kept) {
            $this->line("  Report #{$kept['report_id']} left as it is: {$kept['reason']}");
        }

        $this->info(sprintf('%s %d report(s); %d left as they are.', $dryRun ? 'Would move' : 'Moved', count($result['moved']), count($result['kept'])));

        return self::SUCCESS;
    }
}
