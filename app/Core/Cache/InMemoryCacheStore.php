<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Cache\TaggedCache;

/**
 * The reference in-memory adapter.
 *
 * It exists for three reasons: the contract suite needs an adapter that passes, tests elsewhere
 * need a store that cannot write to disk, and the tag and stale semantics are easiest to read here
 * before an adapter has to make them durable.
 *
 * **Staleness.** `setWithTags()` takes its TTL and an optional stale window. The entry is *fresh*
 * until the TTL expires and *stale* until TTL + stale expires; `get()` returns the value in both
 * windows, because serving a stale page while a refresh runs is the point. Only after the stale
 * window does the entry become a miss. An adapter that cannot signal staleness differently still
 * satisfies this: the caller decides whether a stale serve is acceptable.
 *
 * **Tags.** Each tag carries a version counter. An entry records the versions current when it was
 * written, and is invalid when any of them has moved — so invalidation is a counter increment, not
 * a scan, and one `invalidateTags()` call retires every entry carrying the tag.
 */
final class InMemoryCacheStore implements TaggedCache
{
    /**
     * @var array<string, array{value: mixed, freshUntil: int, staleUntil: int, tags: array<string, int>}>
     */
    private array $entries = [];

    /**
     * @var array<string, int>
     */
    private array $tagVersions = [];

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->liveEntry($key);

        return $entry === null ? $default : $entry['value'];
    }

    public function set(string $key, mixed $value, int $ttlSeconds): bool
    {
        CacheKey::assertValid($key);

        if ($ttlSeconds < 1) {
            return false;
        }

        $this->entries[$key] = [
            'value' => $value,
            'freshUntil' => $this->now() + $ttlSeconds,
            'staleUntil' => $this->now() + $ttlSeconds,
            'tags' => [],
        ];

        return true;
    }

    public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool
    {
        CacheKey::assertValid($key);

        if ($ttlSeconds < 1) {
            return false;
        }

        $versions = [];

        foreach ($tags as $tag) {
            CacheKey::assertValid($tag);
            $versions[$tag] = $this->tagVersions[$tag] ?? 0;
        }

        $now = $this->now();

        $this->entries[$key] = [
            'value' => $value,
            'freshUntil' => $now + $ttlSeconds,
            'staleUntil' => $now + $ttlSeconds + max(0, $staleSeconds),
            'tags' => $versions,
        ];

        return true;
    }

    public function delete(string $key): bool
    {
        $existed = array_key_exists($key, $this->entries);
        unset($this->entries[$key]);

        return $existed;
    }

    public function has(string $key): bool
    {
        return $this->liveEntry($key) !== null;
    }

    public function invalidateTags(array $tags): void
    {
        foreach ($tags as $tag) {
            CacheKey::assertValid($tag);
            $this->tagVersions[$tag] = ($this->tagVersions[$tag] ?? 0) + 1;
        }
    }

    /**
     * Remove every entry. Not part of the contract: a durable adapter has no cheap equivalent, and
     * callers should invalidate tags rather than clear a whole store.
     */
    public function clear(): void
    {
        $this->entries = [];
        $this->tagVersions = [];
    }

    /**
     * True when the entry is past its fresh window but still inside its stale window.
     */
    public function isStale(string $key): bool
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return false;
        }

        $now = $this->now();

        return $now > $entry['freshUntil'] && $now <= $entry['staleUntil'];
    }

    public function count(): int
    {
        $this->purgeExpired();

        return count($this->entries);
    }

    /**
     * @return array{value: mixed, freshUntil: int, staleUntil: int, tags: array<string, int>}|null
     */
    private function liveEntry(string $key): ?array
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($this->now() > $entry['staleUntil']) {
            unset($this->entries[$key]);

            return null;
        }

        foreach ($entry['tags'] as $tag => $version) {
            if (($this->tagVersions[$tag] ?? 0) !== $version) {
                unset($this->entries[$key]);

                return null;
            }
        }

        return $entry;
    }

    private function purgeExpired(): void
    {
        $now = $this->now();

        foreach ($this->entries as $key => $entry) {
            if ($now > $entry['staleUntil']) {
                unset($this->entries[$key]);
            }
        }
    }

    private function now(): int
    {
        return time();
    }
}
