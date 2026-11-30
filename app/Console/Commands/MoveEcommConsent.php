<?php

namespace App\Console\Commands;

use App\Services\Portal\EcommConsentMove;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('portal:move-ecomm-consent {--dry-run : Show which consents would move without writing}')]
#[Description('Move members\' consent to electronic notices from their portal accounts to the members, each audited as a system change')]
class MoveEcommConsent extends Command
{
    public function handle(EcommConsentMove $move): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $move->run($dryRun);

        if ($result['done']) {
            $this->info('Already moved: consent is kept on the member.');

            return self::SUCCESS;
        }

        foreach ($result['moved'] as $row) {
            $this->line(sprintf('  Member #%d: %s, given %s', $row['borrower_id'], $dryRun ? 'would move' : 'moved', $row['consented_at']));
        }

        foreach ($result['kept'] as $row) {
            $this->line("  Member #{$row['borrower_id']} left as it is: {$row['reason']}");
        }

        $this->info(sprintf('%s %d consent(s); %d left as they are.', $dryRun ? 'Would move' : 'Moved', count($result['moved']), count($result['kept'])));

        return self::SUCCESS;
    }
}
