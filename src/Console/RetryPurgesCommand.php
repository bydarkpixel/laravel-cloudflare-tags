<?php

namespace DarkPixel\CloudflareTags\Console;

use DarkPixel\CloudflareTags\PendingPurges;
use Illuminate\Console\Command;

class RetryPurgesCommand extends Command
{
    protected $signature = 'cloudflare-tags:retry';

    protected $description = 'Queue the purges that are still waiting, for example after the queue was down';

    public function handle(PendingPurges $pendingPurges): int
    {
        $this->info($pendingPurges->retry() ? 'The purge is in the queue.' : 'Nothing is waiting.');

        return self::SUCCESS;
    }
}
