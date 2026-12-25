<?php

namespace DarkPixel\CloudflareTags\Concerns;

use DarkPixel\CloudflareTags\CacheTag;
use DarkPixel\CloudflareTags\PageTags;
use DarkPixel\CloudflareTags\PendingPurges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tags every page that loads this model and purges those pages when it changes.
 *
 * @mixin Model
 */
trait HasCacheTags
{
    public static function bootHasCacheTags(): void
    {
        static::retrieved(fn (self $record) => app(PageTags::class)->add($record->cacheTag()));

        // Restoring a soft deleted record is an update.
        static::created(fn (self $record) => $record->purgeCache());
        static::updated(fn (self $record) => $record->purgeCache());
        static::deleted(fn (self $record) => $record->purgeCache());
    }

    public static function cacheTagType(): string
    {
        return Str::kebab(class_basename(static::class));
    }

    /**
     * The tag for pages where new records have to appear.
     */
    public static function listCacheTag(): string
    {
        return CacheTag::forList(static::cacheTagType());
    }

    public function cacheTag(): string
    {
        // Without its key we cannot tell which record it is, for example after
        // select('title'). The list tag is purged when any record changes.
        if (! isset($this->attributes[$this->getKeyName()])) {
            return static::listCacheTag();
        }

        return CacheTag::forRecord(static::cacheTagType(), $this->getKey());
    }

    public function purgeCache(): void
    {
        $purge = fn () => app(PendingPurges::class)->add($this->cacheTag(), static::listCacheTag());

        if ($this->getConnection() === DB::connection()) {
            $purge();

            return;
        }

        // The table of purges is in the default database, so it cannot take
        // part in this transaction and has to wait for its end.
        $this->getConnection()->afterCommit($purge);
    }
}
