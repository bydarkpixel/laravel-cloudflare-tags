<?php

use DarkPixel\CloudflareTags\PendingPurges;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(fn () => Queue::fake());

function purgeUrl(string $type = 'post', int $days = 365): string
{
    Artisan::call('cloudflare-tags:url', ['type' => $type, '--days' => $days]);

    return trim(Str::before(Artisan::output(), "\n"));
}

/** @return array<int, string> */
function requestedTags(): array
{
    return DB::table(PendingPurges::Table)->orderBy('id')->pluck('tag')->all();
}

test('the address purges the lists, and one record when the id is given', function () {
    $this->post(purgeUrl())->assertNoContent();
    expect(requestedTags())->toBe(['post-list']);

    $this->post(purgeUrl().'&id=12')->assertNoContent();
    expect(requestedTags())->toBe(['post-list', 'post-list', 'post-12']);
});

test('the address works on another host, as behind a proxy', function () {
    $this->post(str_replace('http://localhost', 'https://example.com', purgeUrl()))->assertNoContent();
});

test('the CMS is told when the package is off', function () {
    $url = purgeUrl();
    config(['cloudflare-tags.enabled' => false]);

    $this->post($url)->assertServiceUnavailable();
});

test('a changed, unsigned or expired address is refused', function () {
    $url = purgeUrl(days: 1);

    $this->post(str_replace('type=post', 'type=user', $url))->assertForbidden();
    $this->post('cloudflare-tags/purge?type=post')->assertForbidden();

    $this->travel(2)->days();
    $this->post($url)->assertForbidden();

    expect(requestedTags())->toBe([]);
});

test('the request body cannot replace the signed type', function () {
    $this->postJson(purgeUrl(), ['type' => 'user', 'id' => 5])->assertNoContent();

    expect(requestedTags())->toBe(['post-list']);
});

test('an id that is a list is refused', function () {
    $this->post(purgeUrl().'&id[]=1')->assertForbidden();
});

test('the number of days is checked', function () {
    $this->artisan('cloudflare-tags:url', ['type' => 'post', '--days' => '0'])->assertFailed();
    $this->artisan('cloudflare-tags:url', ['type' => 'post', '--days' => 'soon'])->assertFailed();
});

test('tags can be purged from the command line', function () {
    $this->artisan('cloudflare-tags:purge', ['tags' => ['menu', 'post-list']])->assertSuccessful();
    expect(requestedTags())->toBe(['menu', 'post-list']);

    config(['cloudflare-tags.enabled' => false]);
    $this->artisan('cloudflare-tags:purge', ['tags' => ['menu']])->assertFailed();
});

test('tags on the command line can be separated by commas', function () {
    $this->artisan('cloudflare-tags:purge', ['tags' => ['post-1,post-2', ' menu,']])->assertSuccessful();
    expect(requestedTags())->toBe(['post-1', 'post-2', 'menu']);

    $this->artisan('cloudflare-tags:purge', ['tags' => [',']])->assertFailed();
});
