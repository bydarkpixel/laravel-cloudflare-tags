<?php

return [

    /*
     * When this is off, pages get no tags and nothing is purged.
     */
    'enabled' => env('CLOUDFLARE_TAGS_ENABLED', false),

    /*
     * The zone of your site and an API token with the "Cache Purge" permission.
     */
    'zone_id' => env('CLOUDFLARE_ZONE_ID'),
    'api_token' => env('CLOUDFLARE_API_TOKEN'),

    /*
     * How many seconds Cloudflare may keep a page when nothing changes on it.
     */
    'lifetime' => 86400,

    /*
     * A purge waits this many seconds, so changes made close together share one
     * request. Cloudflare's Free plan allows five purge requests per minute.
     */
    'purge_delay' => 15,

    /*
     * The queue for purges. Leave it empty to use the default queue.
     */
    'queue' => env('CLOUDFLARE_TAGS_QUEUE'),

    /*
     * A page whose tags need more bytes than this is not cached. Raise it only
     * together with the header buffer of your web server, which is often 4 KB
     * (fastcgi_buffer_size in nginx).
     */
    'max_header_bytes' => 3000,

    /*
     * The address an external CMS calls after a change. Set it to null to
     * switch the address off.
     */
    'purge_path' => 'cloudflare-tags/purge',

];
