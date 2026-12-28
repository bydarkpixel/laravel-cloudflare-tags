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

        // A tag cannot have a comma, so "post-1,post-2" means two tags.
        $tags = array_filter(array_map(trim(...), explode(',', implode(',', (array) $this->argument('tags')))), filled(...));

        if ($tags === []) {
            $this->error('Nothing was purged: name at least one tag.');

            return self::FAILURE;
        }

        $pendingPurges->add(...array_values($tags));

        $this->info('The purge is in the queue.');

        return self::SUCCESS;
    }
}
