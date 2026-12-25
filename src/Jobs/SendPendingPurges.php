<?php

namespace DarkPixel\CloudflareTags\Jobs;

use DarkPixel\CloudflareTags\CloudflareClient;
use DarkPixel\CloudflareTags\PendingPurges;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Only one of these jobs waits in the queue at a time. It sends every tag that
 * was stored before it started.
 */
class SendPendingPurges implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120, 300, 600];

    /** If the waiting job gets lost, a new one may be queued after this many seconds. */
    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue(config('cloudflare-tags.queue'));
        $this->delay(config('cloudflare-tags.purge_delay'));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(CloudflareClient $cloudflare): void
    {
        DB::table(PendingPurges::Table)->chunkById(1000, function (Collection $purges) use ($cloudflare) {
            $purges
                ->groupBy('tag')
                ->chunk(CloudflareClient::MaxTagsPerRequest)
                ->each(fn (Collection $purgesByTag) => $this->send($purgesByTag->flatten(1), $cloudflare));
        });
    }

    /** @param Collection<int, object{id: int, tag: string}> $purges */
    protected function send(Collection $purges, CloudflareClient $cloudflare): void
    {
        $cloudflare->purge($purges->pluck('tag')->unique()->values()->all());

        // Deleted by id: the same tag may have been added again in the meantime.
        DB::table(PendingPurges::Table)->whereIn('id', $purges->pluck('id'))->delete();
    }
}
