<?php

namespace DarkPixel\CloudflareTags;

class CacheTag
{
    protected const MaxLength = 255;

    public static function forRecord(string $type, int|string $id): string
    {
        return "{$type}-{$id}";
    }

    public static function forList(string $type): string
    {
        return "{$type}-list";
    }

    /**
     * Cloudflare accepts printable ASCII without spaces, and a comma separates
     * tags. Anything else is replaced with its hash, on pages and in purges.
     */
    public static function clean(string $tag): string
    {
        $isAccepted = preg_match('/^[\x21-\x2B\x2D-\x7E]+$/D', $tag) === 1;

        if ($isAccepted && strlen($tag) <= self::MaxLength) {
            return $tag;
        }

        return hash('xxh128', $tag);
    }
}
