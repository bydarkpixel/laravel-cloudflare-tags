<?php

namespace DarkPixel\CloudflareTags\Http;

use DarkPixel\CloudflareTags\CacheTag;
use DarkPixel\CloudflareTags\PendingPurges;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Called by an external CMS. The signature covers the type; the CMS adds the id.
 */
class PurgeController
{
    public function __invoke(Request $request, PendingPurges $pendingPurges): Response
    {
        // The CMS has to know that nothing is purged, so it can report it or try again.
        abort_unless(config('cloudflare-tags.enabled'), 503, 'Cloudflare Tags is switched off.');

        $type = $request->query('type');
        $id = $request->query('id');

        abort_unless(is_string($type), 422, 'The type is missing.');

        $pendingPurges->add(CacheTag::forList($type));

        if (is_string($id)) {
            $pendingPurges->add(CacheTag::forRecord($type, $id));
        }

        return response()->noContent();
    }
}
