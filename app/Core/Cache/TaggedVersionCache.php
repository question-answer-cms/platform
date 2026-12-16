<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Cache\CacheStore;
use QuestionAnswer\Contracts\Cache\TaggedCache;

/**
 * Tag-versioned TaggedCache implementation over any CacheStore (PERF-009, ADR 0003 D4/D5).
 *
 * Each tag holds an independent version token; entries record the tag versions active
 * at write time. Invalidating a tag rotates its token, so all entries under that tag
 * immediately miss without rewriting a shared tag-to-key list and are never served stale
 * (SEC-D-04).
 */
final class TaggedVersionCache implements TaggedCache
{
    private const TAG_KEY_PREFIX = '__tag_v:';

    private const TAG_VERSION_TTL = 2592000;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly CacheStore $store,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->readEnvelope($key);

        if ($entry === null || !$entry['fresh']) {
            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, int $ttlSeconds): bool
    {
        return $this->setWithTags($key, $value, $ttlSeconds, [], 0);
    }

    public function delete(string $key): bool
    {
        return $this->store->delete($key);
    }

    public function has(string $key): bool
    {
        $entry = $this->readEnvelope($key);

        return $entry !== null && $entry['fresh'];
    }

    public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool
    {
        $now = ($this->clock)();
        $freshTtl = max(1, $ttlSeconds);
        $staleWindow = max(0, $staleSeconds);
        $tagVersions = [];

        foreach ($tags as $tag) {
            $clean = trim($tag);

            if ($clean === '') {
                continue;
            }

            $tagVersions[$clean] = $this->currentTagVersion($clean);
        }

        $envelope = [
            'value' => $value,
            'tag_versions' => $tagVersions,
            'fresh_until' => $now + $freshTtl,
            'stale_until' => $now + $freshTtl + $staleWindow,
        ];

        return $this->store->set($key, $envelope, $freshTtl + $staleWindow);
    }

    public function invalidateTags(array $tags): void
    {
        foreach ($tags as $tag) {
            $clean = trim($tag);

            if ($clean === '') {
                continue;
            }

            $this->store->set(
                self::TAG_KEY_PREFIX . $clean,
                bin2hex(random_bytes(8)),
                self::TAG_VERSION_TTL,
            );
        }
    }

    /**
     * Read a tag-validated entry with freshness and stale-window status.
     *
     * Tag-invalidated entries always return null so invalidated content is never served stale.
     *
     * @return array{value: mixed, fresh: bool, withinStaleWindow: bool}|null
     */
    public function readEnvelope(string $key): ?array
    {
        $raw = $this->store->get($key);

        if (!is_array($raw) || !array_key_exists('value', $raw)) {
            return null;
        }

        $tagVersions = $raw['tag_versions'] ?? [];

        if (!is_array($tagVersions)) {
            return null;
        }

        foreach ($tagVersions as $tag => $recordedVersion) {
            if (!is_string($tag) || !is_string($recordedVersion)) {
                return null;
            }

            if ($this->currentTagVersion($tag) !== $recordedVersion) {
                return null;
            }
        }

        $now = ($this->clock)();
        $freshUntil = isset($raw['fresh_until']) && is_int($raw['fresh_until']) ? $raw['fresh_until'] : 0;
        $staleUntil = isset($raw['stale_until']) && is_int($raw['stale_until']) ? $raw['stale_until'] : $freshUntil;

        if ($now <= $freshUntil) {
            return [
                'value' => $raw['value'],
                'fresh' => true,
                'withinStaleWindow' => true,
            ];
        }

        if ($now <= $staleUntil) {
            return [
                'value' => $raw['value'],
                'fresh' => false,
                'withinStaleWindow' => true,
            ];
        }

        return null;
    }

    private function currentTagVersion(string $tag): string
    {
        $key = self::TAG_KEY_PREFIX . $tag;
        $existing = $this->store->get($key);

        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $version = bin2hex(random_bytes(8));
        $this->store->set($key, $version, self::TAG_VERSION_TTL);

        return $version;
    }
}
