<?php

namespace DarkPixel\CloudflareTags\Console;

use DarkPixel\CloudflareTags\PendingPurges;
use Illuminate\Console\Command;

class PurgeTagsCommand extends Command
{
    protected $signature = 'cloudflare-tags:purge {tags* : For example post-12 or post-list}';

    protected $description = 'Queue a purge of all pages with the given tags';

    public function handle(PendingPurges $pendingPurges): int
    {
        if (! config('cloudflare-tags.enabled')) {
            $this->error('Nothing was purged: CLOUDFLARE_TAGS_ENABLED is off.');

            return self::FAILURE;
        }

        $pendingPurges->add(...(array) $this->argument('tags'));

        $this->info('The purge is in the queue.');

        return self::SUCCESS;
    }
}
