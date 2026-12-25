<?php

namespace DarkPixel\CloudflareTags;

/**
 * The tags of the page that is being built now.
 */
class PageTags
{
    protected bool $isCollecting = false;

    /** @var array<string, string> */
    protected array $tags = [];

    public function startCollecting(): void
    {
        $this->isCollecting = true;
    }

    public function add(string ...$tags): void
    {
        // Commands and queue workers load records too, but build no page.
        if (! $this->isCollecting) {
            return;
        }

        foreach ($tags as $tag) {
            $tag = CacheTag::clean($tag);

            $this->tags[$tag] = $tag;
        }
    }

    /** @return array<int, string> */
    public function all(): array
    {
        return array_values($this->tags);
    }
}
