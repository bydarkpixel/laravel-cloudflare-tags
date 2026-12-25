<?php

namespace DarkPixel\CloudflareTags;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudflareClient
{
    public const MaxTagsPerRequest = 100;

    /** @param array<int, string> $tags */
    public function purge(array $tags): void
    {
        $zoneId = config('cloudflare-tags.zone_id');

        $response = Http::withToken(config('cloudflare-tags.api_token'))
            ->timeout(10)
            ->post("https://api.cloudflare.com/client/v4/zones/{$zoneId}/purge_cache", ['tags' => $tags])
            ->throw();

        if ($response->json('success') !== true) {
            throw new RuntimeException("Cloudflare refused the purge: {$response->body()}");
        }
    }
}
