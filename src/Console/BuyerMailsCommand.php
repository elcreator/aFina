<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\BuyerMail\BuyerMailRun;
use Elcreator\aFina\BuyerMail\PackageMails;
use Illuminate\Console\Command;

/** Sends the e-mails to buyers that are due. Run every minute by the CMS scheduler; safe to run by hand. */
class BuyerMailsCommand extends Command
{
    protected $signature = 'afina:buyer-mails:send';

    protected $description = 'Send the e-mails to buyers about documents and payments that are due, when they are turned on.';

    public function handle(BuyerMailRun $mails, PackageMails $packages): int
    {
        $report = $mails->run();
        $packages->finishErasures();
        $this->info("[afina:buyer-mails:send] sent {$report['sent']}, not sent {$report['not_sent']}, unclear {$report['unclear']}.");

        return self::SUCCESS;
    }
}
