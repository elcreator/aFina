<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\BuyerLink;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Encrypts stored credentials and buyer links with the current key, one step before a previous key is removed (docs/connections.md, Secrets). */
class SecretRotateCommand extends Command
{
    protected $signature = 'afina:secret:rotate';

    protected $description = 'Encrypt stored credentials and document links of a previous aFina key with the current one.';

    public function handle(ConnectionRepository $connections): int
    {
        $unreadable = false;

        foreach (['connections' => $connections->rotateCredentials(), 'document links' => BuyerLink::rotate(DB::connection())] as $what => $report) {
            $this->info("[afina:secret:rotate] {$what}: {$report['rewritten']} rewritten, {$report['current']} already current.");

            if ($report['unreadable'] !== []) {
                $unreadable = true;
                $this->error("[afina:secret:rotate] {$what} no configured key can read: " . implode(', ', $report['unreadable']));
            }
        }

        return $unreadable ? self::FAILURE : self::SUCCESS;
    }
}
