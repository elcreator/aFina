<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Review\ReviewDigest;
use Elcreator\aFina\Review\ReviewException;
use Illuminate\Console\Command;

/**
 * Mails the operator the open reviews of every package that registered a ReviewSource, when there are new or
 * overdue ones. Scheduled once a day through the CMS scheduler; safe to run by hand.
 */
class ReviewsDigestCommand extends Command
{
    protected $signature = 'afina:reviews:digest';

    protected $description = 'Mail the operator a digest of open reviews (afina.operator_email).';

    public function handle(ReviewDigest $digest): int
    {
        try {
            $report = $digest->run();
        } catch (ReviewException $e) {
            $this->error('[afina:reviews:digest] ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info('[afina:reviews:digest] ' . ($report['sent'] ? 'sent' : 'not sent: ' . $report['reason']) . '.');

        return self::SUCCESS;
    }
}
