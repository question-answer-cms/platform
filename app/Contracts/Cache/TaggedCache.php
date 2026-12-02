<?php

declare(strict_types=1);

namespace QuestionAnswer\Contracts\Cache;

/**
 * Tag-indexed cache extension enabling surgical invalidation without global flushes.
 *
 * Implementations on the shared-hosting file store use tag versions: each tag
 * has a small version entry, an entry records the versions of its tags when it
 * is written, and a read whose recorded versions differ from the current ones
 * is a miss. Invalidating a tag writes one new random version, so concurrent
 * writers never rewrite a shared tag-to-key list and a lost update cannot
 * resurrect a stale entry. Stale entries age out by TTL and cleanup.
 *
 * See docs/FRAMEWORK_PERFORMANCE.md (section 7-8) and ADR 0003 (D4, D5).
 */
interface TaggedCache extends CacheStore
{
    /**
     * Store a value associated with one or more coarse invalidation tags.
     *
     * @param list<string> $tags e.g. ["question:42", "topic:7", "locale:de"]
     */
    public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool;

    /**
     * Invalidate every entry stored under any of the given tags.
     *
     * Every read that starts after this returns misses those entries. An entry
     * invalidated because its resource stopped being public is never served
     * stale, whatever $staleSeconds it was stored with (SEC-D-04).
     *
     * @param list<string> $tags
     */
    public function invalidateTags(array $tags): void;
}
