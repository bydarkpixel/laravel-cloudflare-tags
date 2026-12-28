<?php

namespace DarkPixel\CloudflareTags\Jobs;

use DarkPixel\CloudflareTags\CloudflareClient;
use DarkPixel\CloudflareTags\PendingPurges;
use DateTimeInterface;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Only one of these jobs waits in the queue at a time. It sends the tags that were
 * stored before it was queued. Newer ones wait for the next job, so that every
 * change gets the whole delay and not only the first one.
 */
class SendPendingPurges implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    protected const NewestJob = 'cloudflare-tags:newest-job';

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120, 300, 600];

    /** If the waiting job gets lost, a new one may be queued after this many seconds. */
    public int $uniqueFor = 600;

    /** The newest purge that this job sends. */
    public int $lastId = PHP_INT_MAX;

    /** Tells this job from a newer one. */
    public string $token = '';

    public function __construct()
    {
        $this->token = Str::random();
        $this->lastId = (int) DB::table(PendingPurges::Table)->max('id');

        $this->onQueue(config('cloudflare-tags.queue'));
        $this->delay(config('cloudflare-tags.purge_delay'));
    }

    public static function dispatchOnce(): void
    {
        $job = new self;

        try {
            dispatch($job);
        } catch (Throwable $exception) {
            // Laravel 12 keeps the lock when the queue does not answer. Every change
            // in the next minutes would then think that a job already waits.
            (new UniqueLock(Cache::store()))->release($job);

            throw $exception;
        }
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(CloudflareClient $cloudflare): void
    {
        if ($this->attempts() === 1) {
            Cache::put(self::NewestJob, $this->token, now()->addDay());
        }

        try {
            $this->sendTags($cloudflare);
        } catch (Throwable $exception) {
            // A newer job sends these tags too. Without this, every change during
            // an outage would leave one more job that tries again for a day.
            if ($this->hasNewerJob()) {
                return;
            }

            throw $exception;
        }

        if (DB::table(PendingPurges::Table)->exists()) {
            self::dispatchOnce();
        }
    }

    protected function hasNewerJob(): bool
    {
        return ! in_array(Cache::get(self::NewestJob), [null, $this->token], strict: true);
    }

    protected function sendTags(CloudflareClient $cloudflare): void
    {
        while (($tags = $this->nextTags())->isNotEmpty()) {
            // Deleted by id: the same tag may be added again while the request runs.
            $ids = $this->purges()->whereIn('tag', $tags)->pluck('id');

            $cloudflare->purge($tags->all());

            $ids->chunk(1000)->each(
                fn (Collection $chunk) => DB::table(PendingPurges::Table)->whereIn('id', $chunk)->delete(),
            );
        }
    }

    /** @return Collection<int, string> */
    protected function nextTags(): Collection
    {
        return $this->purges()
            ->distinct()
            ->orderBy('tag')
            ->limit(CloudflareClient::MaxTagsPerRequest)
            ->pluck('tag');
    }

    protected function purges(): Builder
    {
        return DB::table(PendingPurges::Table)->where('id', '<=', $this->lastId);
    }
}
