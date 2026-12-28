# Laravel Cloudflare Tags

Cache whole pages in Cloudflare and purge only the pages that show a changed record.

```php
Route::get('/posts/{post}', [PostController::class, 'show'])->middleware('cloudflare-tags');
```

The package notices which records a page loads and sends their tags to Cloudflare: `Cache-Tag: post-1,author-7`. When post 1 changes, every page that showed it is purged: the post, the lists, the home page. All other pages stay cached. You do not keep a list of addresses.

Works on every Cloudflare plan, including Free.

## Install

You need PHP 8.3 or newer, Laravel 12 or 13, and a running queue worker.

The package is not on Packagist yet, so tell Composer where it is:

```sh
composer config repositories.cloudflare-tags vcs https://github.com/bydarkpixel/laravel-cloudflare-tags
composer require bydarkpixel/laravel-cloudflare-tags:^0.1
php artisan migrate
```

Composer writes the exact commit into `composer.lock`. Commit that file, and read the [release notes](https://github.com/bydarkpixel/laravel-cloudflare-tags/releases) before you update.

Create an API token with only the **Cache Purge** permission for your zone and add it to `.env`:

```sh
CLOUDFLARE_TAGS_ENABLED=true
CLOUDFLARE_ZONE_ID=your-zone-id
CLOUDFLARE_API_TOKEN=your-token
```

## Set up

### 1. Models

Add the trait to every model that visitors can see on a page.

```php
use DarkPixel\CloudflareTags\Concerns\HasCacheTags;

class Post extends Model
{
    use HasCacheTags;
}
```

### 2. Routes

A page is cached only when it sets no cookies. Laravel's `web` group always sets two, so public pages need their own route file without a session.

```php
// bootstrap/app.php
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

->withRouting(
    web: __DIR__.'/../routes/web.php',
    then: function () {
        Route::middleware(['cloudflare-tags', SubstituteBindings::class])
            ->group(base_path('routes/public.php'));
    },
)
```

Name `cloudflare-tags` first, before your own middleware, so it sees everything they load and change.

Without a session these pages have no `auth()`, `@csrf`, flash messages or `$errors`. Everyone gets the same page, so load personal parts, such as a cart, in a separate request.

### 3. Lists

A new post is not on any page yet, so no page has its tag. Give pages that must show new records the list tag:

```php
Route::get('/posts', [PostController::class, 'index'])->middleware('cloudflare-tags:post-list');
```

A page with a list tag is purged when any record of that kind is created, changed or deleted.

### 4. Scheduler

If the queue is down at the moment of a change, its tags stay in the table until the next change. This command sends them:

```php
// routes/console.php
Schedule::command('cloudflare-tags:retry')->everyTenMinutes();
```

### 5. Cloudflare

Cloudflare does not cache HTML until you ask it to. Add a Cache Rule for your public pages:

| Setting | Value |
| --- | --- |
| Cache eligibility | Eligible for cache |
| Edge TTL | Use cache-control header if present, bypass cache if not |
| Browser TTL | Respect origin |

Do not choose "Ignore cache-control header" for Edge TTL. Cloudflare would then also cache the pages this package leaves out. Without "Respect origin", browsers may keep an old page for four hours, and a purge does not reach them.

If your site is behind Cloudflare and uses `trustProxies(at: '*')`, trust only the headers that Cloudflare sets. Otherwise a visitor can send `X-Forwarded-Port` or `X-Forwarded-Prefix`, and the links on the cached page change for everyone:

```php
// bootstrap/app.php
use Illuminate\Http\Request;

->withMiddleware(function (Middleware $middleware) {
    $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
})
```

To check, open a page twice: the second answer has `cf-cache-status: HIT`. Cloudflare removes the `Cache-Tag` header before it answers, so look for that one on your own server.

## What is not cached

The package leaves a page alone when any of these is true:

- the request is not GET or HEAD, has an `Authorization` header, or a user is signed in through any guard
- the answer is not `200`, sets a cookie, or depends on a request header (`Vary`)
- you set `private`, `no-store` or `no-cache` yourself
- it is a streamed response
- no record was loaded and the route has no tags
- the tags do not fit into the header (a warning goes to the log)

If a page sets its own `Cache-Control: public, max-age=60`, that lifetime stays and only the tags are added.

## What it cannot see

Laravel tells the package about records that Eloquent loads and saves. In these cases, help it:

| Case | What to do |
| --- | --- |
| A query without models: `Post::where(…)->update(…)`, `DB::table(…)` | call `$post->purgeCache()` or run `php artisan cloudflare-tags:purge post-list` |
| `attach()`, `detach()`, `sync()` | call `$post->purgeCache()` |
| Records that come from `Cache::remember()` | add the tag to the route |
| Numbers and values without records: `Post::count()`, `Post::pluck('title')` | add the tag `post-list` to the route |
| Records loaded before the middleware runs, for example in a service provider | add the tag to the route |
| A new child record, for example a comment on the page of its post | call `$comment->post->purgeCache()` in the `created` event of the child, or add `comment-list` to the route |
| A parent that changes through `$touches` | call `$comment->post->purgeCache()` in the `saved` event of the child |
| View counters that would purge a page on every visit | use `$post->incrementQuietly('views')` |

## A CMS outside Laravel

If another system changes the content, let it call a signed address:

```sh
php artisan cloudflare-tags:url post --days=365
```

Send a `POST` request there after a change. It purges the pages with the `post-list` tag. Add `&id=15` to purge the pages that show post 15 as well. The answer is `204`, or `503` when the package is off. The address stops working after the given number of days, so note the date.

## How a purge works

1. The tags of a changed record are saved to a table in the same database transaction. If the transaction is rolled back, nothing is purged.
2. After 15 seconds one job sends the collected tags together, up to 100 per request. A change that comes while the job waits goes into the next one, so its purge can take up to 30 seconds. The Free plan allows five requests per minute.
3. If Cloudflare does not answer, the job tries again for a day. The tags stay in the table until Cloudflare accepts them, and later changes or `cloudflare-tags:retry` send them again.

When Cloudflare or the queue fails, the record is still saved. Only the table has to exist, so migrate before you switch the package on. With `QUEUE_CONNECTION=sync` there is no delay and no second try, so use a real queue in production.

A page that was started before a change and finished after the purge brings the old text back until the next change or the end of its `lifetime`. If some of your pages need longer than 15 seconds to build, raise `purge_delay`.

## Options

Publish the settings with `php artisan vendor:publish --tag=cloudflare-tags-config`.

| Option | Default | What it does |
| --- | --- | --- |
| `lifetime` | `86400` | seconds Cloudflare keeps a page that does not change |
| `purge_delay` | `15` | seconds that every change waits at least before its purge |
| `queue` | default queue | the queue for purges |
| `max_header_bytes` | `3000` | a page with longer tags is not cached; nginx often allows 4 KB for all headers |
| `purge_path` | `cloudflare-tags/purge` | the address for a CMS, `null` switches it off |

A model can have its own tag name:

```php
public static function cacheTagType(): string
{
    return 'article';
}
```

A model that extends another model and keeps its table uses the name of the parent: `FeaturedPost extends Post` gets the tags `post-1` and `post-list`.

## Development

```sh
composer install
composer check    # code style, static analysis and tests
composer format   # fix the code style
```

The tests never call Cloudflare.

## Help

Questions and bugs: [open an issue](https://github.com/bydarkpixel/laravel-cloudflare-tags/issues). If you want somebody to set this up for you, write to [DarkPixel](https://dark-pixel.com).

## License

MIT
