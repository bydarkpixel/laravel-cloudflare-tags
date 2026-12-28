<?php

namespace DarkPixel\CloudflareTags\Concerns;

use DarkPixel\CloudflareTags\CacheTag;
use DarkPixel\CloudflareTags\PageTags;
use DarkPixel\CloudflareTags\PendingPurges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionClass;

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

    /**
     * A model that extends another one and keeps its table shows the same records,
     * so both share the name of the parent.
     */
    public static function cacheTagType(): string
    {
        $parent = get_parent_class(static::class);

        if ($parent && static::hasSameRecordsAs($parent)) {
            return $parent::cacheTagType();
        }

        return Str::kebab(class_basename(static::class));
    }

    protected static function hasSameRecordsAs(string $parent): bool
    {
        return is_subclass_of($parent, Model::class)
            && method_exists($parent, 'cacheTagType')
            && ! (new ReflectionClass($parent))->isAbstract()
            && $parent::query()->getModel()->getTable() === static::query()->getModel()->getTable();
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

    /**
     * Pages from before a changed key, for example a new slug, still have the old tag.
     *
     * @return array<int, string>
     */
    protected function previousCacheTag(): array
    {
        $previousKey = $this->getOriginal($this->getKeyName());

        if (! $this->exists || $previousKey === null) {
            return [];
        }

        return [CacheTag::forRecord(static::cacheTagType(), $previousKey)];
    }

    public function purgeCache(): void
    {
        $tags = array_unique([$this->cacheTag(), ...$this->previousCacheTag(), static::listCacheTag()]);
        $purge = fn () => app(PendingPurges::class)->add(...$tags);

        if ($this->getConnection() === DB::connection()) {
            $purge();

            return;
        }

        // The table of purges is in the default database, so it cannot take
        // part in this transaction and has to wait for its end.
        $this->getConnection()->afterCommit($purge);
    }
}
