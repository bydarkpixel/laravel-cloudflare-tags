<?php

namespace DarkPixel\CloudflareTags;

use DarkPixel\CloudflareTags\Jobs\SendPendingPurges;
use Illuminate\Support\Facades\DB;

class PendingPurges
{
    public const Table = 'cloudflare_tag_purges';

    /**
     * The tags are stored inside the current database transaction, so they
     * disappear with it when it is rolled back.
     */
    public function add(string ...$tags): void
    {
        if (! config('cloudflare-tags.enabled')) {
            return;
        }

        DB::table(self::Table)->insert(array_map(
            fn (string $tag) => ['tag' => CacheTag::clean($tag)],
            array_values($tags),
        ));

        // The change is already saved, so a queue that fails must not break it.
        DB::afterCommit(fn () => rescue(fn () => SendPendingPurges::dispatchOnce()));
    }

    /**
     * Tags can be left behind, for example when the queue did not answer after a change.
     */
    public function retry(): bool
    {
        if (! config('cloudflare-tags.enabled') || DB::table(self::Table)->doesntExist()) {
            return false;
        }

        SendPendingPurges::dispatchOnce();

        return true;
    }
}
