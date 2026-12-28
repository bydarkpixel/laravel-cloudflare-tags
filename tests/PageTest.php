<?php

use DarkPixel\CloudflareTags\PageTags;
use DarkPixel\CloudflareTags\Tests\Fixtures\ArchivedPost;
use DarkPixel\CloudflareTags\Tests\Fixtures\FeaturedPost;
use DarkPixel\CloudflareTags\Tests\Fixtures\Post;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Post::withoutEvents(fn () => Post::create(['title' => 'First']));
    Post::withoutEvents(fn () => Post::create(['title' => 'Second']));

    Route::middleware([SubstituteBindings::class, 'cloudflare-tags'])
        ->get('posts/{post}', fn (Post $post) => $post->title);
});

afterEach(fn () => Model::preventAccessingMissingAttributes(false));

function addPage(Closure $page, string $middleware = 'cloudflare-tags'): void
{
    Route::middleware($middleware)->any('page', $page);
}

function showPosts(): string
{
    return Post::all()->pluck('title')->join(', ');
}

test('a page gets the tag of the record from its address', function () {
    $this->get('posts/2')
        ->assertOk()
        ->assertHeader('Cache-Tag', 'post-2')
        ->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=86400');
});

test('a page gets the tags of all records it loads, each once', function () {
    addPage(fn () => showPosts().showPosts());

    $this->get('page')->assertHeader('Cache-Tag', 'post-1,post-2');
});

test('tags can be added on the route and by hand', function () {
    addPage(function (PageTags $pageTags) {
        $pageTags->add('menu', 'главная страница');

        return 'Page';
    }, 'cloudflare-tags:post-list,footer');

    $this->get('page')->assertHeader('Cache-Tag', 'post-list,footer,menu,'.hash('xxh128', 'главная страница'));
});

test('a record without its key falls back to the list tag', function () {
    Model::preventAccessingMissingAttributes();
    addPage(fn () => Post::query()->select('title')->first()?->title);

    $this->get('page')->assertHeader('Cache-Tag', 'post-list');
});

test('the tags of one page do not reach the next one', function () {
    $this->get('posts/1')->assertHeader('Cache-Tag', 'post-1');

    $this->app->forgetScopedInstances();

    $this->get('posts/2')->assertHeader('Cache-Tag', 'post-2');
});

test('records loaded outside of a page are not collected', function () {
    showPosts();

    expect(app(PageTags::class)->all())->toBe([]);
});

test('a page is left alone when it is not the same for everyone', function (Closure $page) {
    addPage($page);

    $this->get('page')->assertHeaderMissing('Cache-Tag');
})->with([
    'cookie' => [fn () => response(showPosts())->cookie('cart', '1')],
    'private' => [fn () => response(showPosts())->header('Cache-Control', 'private')],
    'no-store' => [fn () => response(showPosts())->header('Cache-Control', 'no-store')],
    'no-cache' => [fn () => response(showPosts())->header('Cache-Control', 'no-cache')],
    'private and no-cache' => [fn () => response(showPosts())->header('Cache-Control', 'private, no-cache')],
    'private with a lifetime' => [fn () => response(showPosts())->header('Cache-Control', 'private, max-age=60')],
    'different versions' => [fn () => response(showPosts())->header('Vary', 'Accept-Encoding, X-Inertia')],
    'loaded while sending' => [fn () => response()->stream(fn () => print (showPosts()))],
    'not found' => [fn () => response(showPosts(), 404)],
    'redirect' => [fn () => redirect(showPosts())],
    'error' => [fn () => abort(500, showPosts())],
]);

test('a page with a session is not cached', function () {
    Route::middleware(['web', 'cloudflare-tags'])->get('account', fn () => showPosts());

    $response = $this->get('account')->assertOk()->assertHeaderMissing('Cache-Tag');

    expect($response->headers->get('Cache-Control'))->toContain('private');
});

test('a page for a signed in user is not cached, however they signed in', function () {
    Auth::viaRequest('header', fn () => new GenericUser(['id' => 1]));
    config(['auth.guards.header' => ['driver' => 'header']]);
    Route::middleware(['cloudflare-tags', 'auth:header'])->get('account', fn () => showPosts());

    $this->get('account')->assertOk()->assertHeaderMissing('Cache-Tag');
});

test('a page for a user of a second guard is not cached', function () {
    config(['auth.guards.admin' => ['driver' => 'session', 'provider' => 'users']]);
    addPage(function () {
        Auth::guard('admin')->setUser(new GenericUser(['id' => 1]));

        return showPosts();
    });

    $response = $this->get('page')->assertOk()->assertHeaderMissing('Cache-Tag');

    expect($response->headers->get('Cache-Control'))->toContain('private');
});

test('a guard that cannot be created does not break the page', function () {
    config(['auth.guards.old' => ['driver' => 'removed']]);
    addPage(fn () => Auth::hasUser() ? 'User' : showPosts());

    $this->get('page')->assertOk()->assertHeader('Cache-Tag', 'post-1,post-2');
});

test('global middleware can still make a page personal', function (string $header, string $value) {
    app()->instance('global-middleware', new class($header, $value)
    {
        public function __construct(protected string $header, protected string $value) {}

        public function handle(Request $request, Closure $next): mixed
        {
            $response = $next($request);
            $response->headers->set($this->header, $this->value);

            return $response;
        }
    });
    app(Kernel::class)->pushMiddleware('global-middleware');

    $response = $this->get('posts/1')->assertOk()->assertHeaderMissing('Cache-Tag');

    expect($response->headers->get('Cache-Control'))->toContain('private')->not->toContain('s-maxage');
})->with([
    'cookie' => ['Set-Cookie', 'visitor=1'],
    'different versions' => ['Vary', 'Origin'],
    'private' => ['Cache-Control', 'private, max-age=60'],
]);

test('a model that extends another one shares its tags when it has the same table', function () {
    expect(FeaturedPost::first()?->cacheTag())->toBe('post-1')
        ->and(FeaturedPost::listCacheTag())->toBe('post-list')
        ->and(ArchivedPost::listCacheTag())->toBe('archived-post-list');
});

test('a page keeps the lifetime it has chosen', function () {
    addPage(fn () => response(showPosts())->header('Cache-Control', 'public, max-age=60'));

    $this->get('page')
        ->assertHeader('Cache-Tag', 'post-1,post-2')
        ->assertHeader('Cache-Control', 'max-age=60, public');
});

test('a request with a token is not cached', function () {
    $this->withToken('secret')->get('posts/1')->assertOk()->assertHeaderMissing('Cache-Tag');
});

test('only reading is cached', function () {
    addPage(fn (Request $request) => showPosts());

    $this->post('page')->assertOk()->assertHeaderMissing('Cache-Tag');
});

test('a page without tags is not cached, because it could not be purged', function () {
    addPage(fn () => 'About us');

    $this->get('page')
        ->assertHeaderMissing('Cache-Tag')
        ->assertHeader('Cache-Control', 'no-cache, private');
});

test('a page with too many tags is not cached and is written to the log', function () {
    config(['cloudflare-tags.max_header_bytes' => 10]);
    Log::spy();
    addPage(fn () => showPosts());

    $this->get('page')->assertOk()->assertHeaderMissing('Cache-Tag');

    Log::shouldHaveReceived('warning')->once();
});

test('nothing changes when the package is off', function () {
    config(['cloudflare-tags.enabled' => false]);

    $this->get('posts/1')->assertOk()->assertHeaderMissing('Cache-Tag');
});
