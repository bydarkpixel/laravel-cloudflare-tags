<?php

namespace DarkPixel\CloudflareTags\Http;

use Closure;
use DarkPixel\CloudflareTags\PageTags;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AddCacheTags
{
    protected const MaxTags = 1000;

    public function __construct(protected PageTags $pageTags) {}

    public function handle(Request $request, Closure $next, string ...$tags): Response
    {
        if (! config('cloudflare-tags.enabled')) {
            return $next($request);
        }

        $this->pageTags->startCollecting();
        $this->pageTags->add(...$tags);

        $response = $next($request);

        if ($this->isSameForEveryone($request, $response) && $this->hasUsableTags($request)) {
            $this->allowCaching($response);
        }

        return $response;
    }

    protected function isSameForEveryone(Request $request, Response $response): bool
    {
        if (! $request->isMethodCacheable() || $response->getStatusCode() !== Response::HTTP_OK) {
            return false;
        }

        if ($request->headers->has('Authorization') || Auth::hasUser()) {
            return false;
        }

        if ($response->headers->getCookies() !== []) {
            return false;
        }

        // It loads its records later, when the header is already sent.
        if ($response instanceof StreamedResponse) {
            return false;
        }

        // Cloudflare ignores Vary and would give one visitor's version to all.
        if (array_diff(array_map(strtolower(...), $response->getVary()), ['accept-encoding']) !== []) {
            return false;
        }

        return $this->allowsSharedCache($response);
    }

    protected function allowsSharedCache(Response $response): bool
    {
        if (! $this->hasOwnCacheControl($response)) {
            return true;
        }

        foreach (['private', 'no-store', 'no-cache'] as $directive) {
            if ($response->headers->hasCacheControlDirective($directive)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Without a header of its own, a page gets "no-cache, private". A page that
     * asks for "no-cache" gets the same text, but only the default gives way
     * when another directive is added.
     */
    protected function hasOwnCacheControl(Response $response): bool
    {
        if ($response->headers->get('Cache-Control') !== 'no-cache, private') {
            return true;
        }

        $headers = clone $response->headers;
        $headers->addCacheControlDirective('max-age', '0');

        return $headers->hasCacheControlDirective('no-cache');
    }

    protected function hasUsableTags(Request $request): bool
    {
        $tags = $this->pageTags->all();

        // Without tags the page could not be purged.
        if ($tags === []) {
            return false;
        }

        $isTooLong = strlen(implode(',', $tags)) > config('cloudflare-tags.max_header_bytes');

        if ($isTooLong || count($tags) > self::MaxTags) {
            Log::warning('This page has too many cache tags and is not cached.', [
                'path' => $request->path(),
                'tags' => count($tags),
            ]);

            return false;
        }

        return true;
    }

    protected function allowCaching(Response $response): void
    {
        $response->headers->set('Cache-Tag', implode(',', $this->pageTags->all()));

        if ($this->hasOwnCacheControl($response)) {
            return;
        }

        // Browsers ask again every time, because a purge does not reach them.
        $response->headers->set('Cache-Control', 'public, max-age=0, s-maxage='.config('cloudflare-tags.lifetime'));
    }
}
