<?php

use DarkPixel\CloudflareTags\CloudflareClient;
use DarkPixel\CloudflareTags\Jobs\SendPendingPurges;
use DarkPixel\CloudflareTags\PendingPurges;
use DarkPixel\CloudflareTags\Tests\Fixtures\Post;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

function createPost(): Post
{
    return Post::withoutEvents(fn () => Post::create(['title' => 'First']));
}

/** @return array<int, string> */
function pendingTags(): array
{
    return DB::table(PendingPurges::Table)->orderBy('id')->pluck('tag')->all();
}

function sendPendingPurges(): void
{
    (new SendPendingPurges)->handle(new CloudflareClient);
}

function fakeCloudflare(): void
{
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
}

test('every change of a record purges its pages and the lists', function (Closure $change) {
    Queue::fake();
    $post = createPost();

    $change($post);

    expect(pendingTags())->toBe(['post-1', 'post-list']);
    Queue::assertPushed(SendPendingPurges::class, 1);
})->with([
    'updated' => [fn (Post $post) => $post->update(['title' => 'New'])],
    'deleted' => [fn (Post $post) => $post->delete()],
    'deleted for good' => [fn (Post $post) => $post->forceDelete()],
    'by hand' => [fn (Post $post) => $post->purgeCache()],
]);

test('creating and restoring purge too', function () {
    Queue::fake();

    Post::create(['title' => 'New']);
    expect(pendingTags())->toBe(['post-1', 'post-list']);

    DB::table('posts')->update(['deleted_at' => now()]);
    DB::table(PendingPurges::Table)->delete();

    Post::withTrashed()->sole()->restore();
    expect(pendingTags())->toBe(['post-1', 'post-list']);
});

test('saving without a change and quiet counters purge nothing', function () {
    Queue::fake();
    $post = createPost();

    $post->save();
    $post->incrementQuietly('views');

    expect(pendingTags())->toBe([]);
    Queue::assertNothingPushed();
});

test('nothing is stored when the package is off', function () {
    Queue::fake();
    config(['cloudflare-tags.enabled' => false]);

    Post::create(['title' => 'New']);

    expect(pendingTags())->toBe([]);
    Queue::assertNothingPushed();
});

test('the purge waits for the transaction', function () {
    Queue::fake();

    DB::transaction(function () {
        Post::create(['title' => 'New']);

        Queue::assertNothingPushed();
    });

    Queue::assertPushed(SendPendingPurges::class, 1);
});

test('a rolled back change purges nothing and does not block the next one', function () {
    Queue::fake();

    rescue(fn () => DB::transaction(function () {
        Post::create(['title' => 'New']);

        throw new RuntimeException('Stop');
    }), report: false);

    expect(pendingTags())->toBe([]);
    Queue::assertNothingPushed();

    Post::create(['title' => 'New']);

    Queue::assertPushed(SendPendingPurges::class, 1);
});

test('a record in another database purges after its own transaction', function () {
    Queue::fake();
    config(['database.connections.cms' => config('database.connections.testing')]);
    $post = createPost()->setConnection('cms');

    DB::connection('cms')->transaction(function () use ($post) {
        $post->purgeCache();

        expect(pendingTags())->toBe([]);
    });

    expect(pendingTags())->toBe(['post-1', 'post-list']);
    Queue::assertPushed(SendPendingPurges::class, 1);
});

test('a record is saved even when the purge fails at once', function () {
    config(['queue.default' => 'sync']);
    Http::fake(['api.cloudflare.com/*' => Http::response(status: 429)]);
    Exceptions::fake();

    Post::create(['title' => 'New']);

    expect(pendingTags())->toBe(['post-1', 'post-list']);
    Exceptions::assertReported(RequestException::class);
});

test('a change that comes while the job waits gets the whole delay too', function () {
    $this->loadLaravelMigrations();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
    fakeCloudflare();
    $this->freezeSecond();
    $work = fn () => Artisan::call('queue:work', ['--once' => true]);

    app(PendingPurges::class)->add('post-1');
    $this->travel(14)->seconds();
    app(PendingPurges::class)->add('post-2');

    $this->travel(1)->seconds();
    $work();
    Http::assertSentCount(1);
    expect(pendingTags())->toBe(['post-2']);

    $this->travel(14)->seconds();
    $work();
    Http::assertSentCount(1);

    $this->travel(1)->seconds();
    $work();
    Http::assertSentCount(2);
    expect(pendingTags())->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a new key purges the pages with the old one', function () {
    Queue::fake();
    $post = createPost();

    $post->update(['id' => 7]);
    expect(pendingTags())->toBe(['post-7', 'post-1', 'post-list']);

    $post->update(['title' => 'New']);
    expect(array_slice(pendingTags(), 3))->toBe(['post-7', 'post-list']);
});

test('many changes share one job, which waits and uses the chosen queue', function () {
    Queue::fake();
    config(['cloudflare-tags.queue' => 'purges', 'cloudflare-tags.purge_delay' => 20]);

    foreach (range(1, 5) as $number) {
        Post::create(['title' => "Post {$number}"]);
    }

    Queue::assertPushed(SendPendingPurges::class, 1);
    Queue::assertPushedOn('purges', SendPendingPurges::class, fn (SendPendingPurges $job) => $job->delay === 20);
});

test('tags are sent once and then removed', function () {
    fakeCloudflare();
    Queue::fake();
    $post = createPost();
    $post->update(['title' => 'Second']);
    $post->update(['title' => 'Third']);

    sendPendingPurges();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.cloudflare.com/client/v4/zones/zone/purge_cache'
        && $request->hasHeader('Authorization', 'Bearer token')
        && $request->data() === ['tags' => ['post-1', 'post-list']]);
    expect(pendingTags())->toBe([]);
});

test('no request is sent when nothing waits', function () {
    fakeCloudflare();

    sendPendingPurges();

    Http::assertNothingSent();
});

test('one request has at most 100 tags', function () {
    fakeCloudflare();
    Queue::fake();
    app(PendingPurges::class)->add(...array_map(fn (int $id) => "post-{$id}", range(1, 250)));

    sendPendingPurges();

    expect(Http::recorded()->map(fn (array $exchange) => count($exchange[0]->data()['tags']))->all())->toBe([100, 100, 50]);
    expect(pendingTags())->toBe([]);
});

test('tags that look like numbers stay text', function () {
    fakeCloudflare();
    Queue::fake();
    app(PendingPurges::class)->add('12');

    sendPendingPurges();

    Http::assertSent(fn (Request $request) => $request->body() === '{"tags":["12"]}');
});

test('a tag added while the request runs is kept for the next one', function () {
    Queue::fake();
    Http::fake(function () {
        app(PendingPurges::class)->add('post-1');

        return Http::response(['success' => true]);
    });
    app(PendingPurges::class)->add('post-1');

    sendPendingPurges();

    expect(pendingTags())->toBe(['post-1']);
});

test('tags are kept when Cloudflare fails', function (array $body, int $status, string $exception) {
    Queue::fake();
    Http::fake(['api.cloudflare.com/*' => Http::response($body, $status)]);
    app(PendingPurges::class)->add('post-1');

    expect(fn () => sendPendingPurges())->toThrow($exception);
    expect(pendingTags())->toBe(['post-1']);
})->with([
    'too many requests' => [[], 429, RequestException::class],
    'server error' => [[], 500, RequestException::class],
    'refused' => [['success' => false, 'errors' => [['code' => 1016]]], 200, RuntimeException::class],
]);

test('a job keeps trying for a day', function () {
    $this->loadLaravelMigrations();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
    Http::fake(['api.cloudflare.com/*' => Http::response(status: 429)]);
    Post::create(['title' => 'New']);

    foreach (range(1, 20) as $attempt) {
        $this->travel(11)->minutes();
        Artisan::call('queue:work', ['--once' => true, '--tries' => 1]);
    }

    Http::assertSentCount(20);
    expect(DB::table('jobs')->count())->toBe(1);

    $this->travel(1)->days();
    Artisan::call('queue:work', ['--once' => true]);
    expect(DB::table('jobs')->count())->toBe(0);
});

test('a real queue sends the purge after the delay and tries again after a failure', function () {
    $this->loadLaravelMigrations();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
    Http::fakeSequence('api.cloudflare.com/*')->pushStatus(500)->push(['success' => true]);

    Post::create(['title' => 'New']);
    Artisan::call('queue:work', ['--once' => true]);
    Http::assertNothingSent();

    $this->travel(16)->seconds();
    Artisan::call('queue:work', ['--once' => true]);
    Http::assertSentCount(1);
    expect(pendingTags())->toBe(['post-1', 'post-list']);

    $this->travel(31)->seconds();
    Artisan::call('queue:work', ['--once' => true]);
    Http::assertSentCount(2);
    expect(pendingTags())->toBe([]);
    expect(DB::table('jobs')->count())->toBe(0);
});

test('changes during an outage leave one job that tries again', function () {
    $this->loadLaravelMigrations();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
    $isDown = true;
    Http::fake(function () use (&$isDown) {
        return $isDown ? Http::response(status: 500) : Http::response(['success' => true]);
    });

    foreach (range(1, 6) as $number) {
        app(PendingPurges::class)->add("post-{$number}");
        $this->travel(16)->seconds();
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    }

    $this->travel(11)->minutes();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    expect(DB::table('jobs')->count())->toBe(1);

    $isDown = false;
    $this->travel(11)->minutes();
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    expect(pendingTags())->toBe([])
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('a tag that was stored many times is sent once', function () {
    fakeCloudflare();
    Queue::fake();

    foreach (range(1, 1200) as $number) {
        app(PendingPurges::class)->add('post-list');
    }

    sendPendingPurges();

    Http::assertSentCount(1);
    expect(pendingTags())->toBe([]);
});

test('a queue that is down does not block the next change', function () {
    $this->loadLaravelMigrations();
    config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
    Exceptions::fake();

    Schema::rename('jobs', 'jobs_away');
    app(PendingPurges::class)->add('post-1');
    Exceptions::assertReported(QueryException::class);

    Schema::rename('jobs_away', 'jobs');
    app(PendingPurges::class)->add('post-2');
    expect(DB::table('jobs')->count())->toBe(1);
});

test('tags that were left behind can be sent again', function () {
    Queue::fake();
    $this->artisan('cloudflare-tags:retry')->assertSuccessful();
    Queue::assertNothingPushed();

    DB::table(PendingPurges::Table)->insert(['tag' => 'post-1']);
    $this->artisan('cloudflare-tags:retry')->assertSuccessful();
    Queue::assertPushed(SendPendingPurges::class, 1);
});
