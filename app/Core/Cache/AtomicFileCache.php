<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use InvalidArgumentException;
use JsonException;
use QuestionAnswer\Contracts\Cache\TaggedCache;

/**
 * A durable cache adapter that replaces entries atomically, on the shared-hosting filesystem.
 *
 * **Atomicity.** Every entry is written to a temporary file in the same directory and `rename()`d
 * over its target. `rename()` within one filesystem is atomic, so a concurrent reader opens either
 * the previous entry or the new one — never a truncated file. The temporary name carries the PID
 * and random bytes so two writers never collide on it.
 *
 * **No `unserialize()`, ever.** Values are JSON, and a value that is not a scalar, array or null is
 * refused at write time. `unserialize()` on a cache file is a code-execution primitive the moment
 * an attacker can write one byte into the cache directory — an uploaded avatar named `.cache.php`,
 * a backup restored with the wrong owner — and a cache is exactly the kind of directory that ends
 * up world-writable by accident. JSON has no object construction, so the worst a hostile entry can
 * do is fail to decode.
 *
 * **Corruption is a miss, not an error.** A file that does not decode, or does not carry the
 * expected fields, is deleted and treated as absent: a cache that raises on its own damaged entry
 * turns one bad write into an outage.
 *
 * **Tags are version counters in their own files.** Writing an entry records the current version of
 * each of its tags; invalidating increments the version, which retires every entry that recorded
 * the old one without scanning the cache.
 */
final class AtomicFileCache implements TaggedCache
{
    private const ENTRY_SUFFIX = '.json';

    private const TEMP_SUFFIX = '.tmp';

    public function __construct(
        private readonly string $directory,
        private readonly int $fileMode = 0640,
        private readonly int $directoryMode = 0750,
        private readonly float $jitterRatio = 0.1,
    ) {
        if ($this->jitterRatio < 0.0 || $this->jitterRatio > 1.0) {
            throw new InvalidArgumentException('The jitter ratio must be between 0 and 1.');
        }
    }

    /**
     * The extra seconds added to a TTL, up to the configured share of it.
     *
     * Jitter exists to stop a cohort of entries written together - a sitemap rebuild, a deploy that
     * warms the cache - from expiring in the same second and stampeding the database together. Ten
     * percent is enough to spread the cohort and small enough that callers still get roughly the TTL
     * they asked for.
     */
    public function jitterSeconds(int $ttlSeconds): int
    {
        if ($this->jitterRatio <= 0.0) {
            return 0;
        }

        return random_int(0, (int) ceil($ttlSeconds * $this->jitterRatio));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->readEntry($key);

        return $entry === null ? $default : $entry['value'];
    }

    public function set(string $key, mixed $value, int $ttlSeconds): bool
    {
        return $this->setWithTags($key, $value, $ttlSeconds, []);
    }

    public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool
    {
        CacheKey::assertValid($key);
        $this->assertStorable($value);

        if ($ttlSeconds < 1) {
            return false;
        }

        $versions = [];

        foreach ($tags as $tag) {
            CacheKey::assertValid($tag);
            $versions[$tag] = $this->tagVersion($tag);
        }

        $now = time();
        $freshUntil = $now + $ttlSeconds + $this->jitterSeconds($ttlSeconds);

        $payload = [
            'fresh' => $freshUntil,
            'stale' => $freshUntil + max(0, $staleSeconds),
            'tags' => $versions,
            'value' => $value,
        ];

        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // A value that cannot be encoded is a caller error, not a cache failure.
            throw new InvalidArgumentException('The cache value cannot be encoded as JSON.');
        }

        return $this->writeAtomically($this->entryPath($key), $encoded);
    }

    public function delete(string $key): bool
    {
        $path = $this->entryPath($key);

        if (!is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    public function has(string $key): bool
    {
        return $this->readEntry($key) !== null;
    }

    /**
     * True when the entry exists but is past its fresh window and inside its stale window.
     *
     * The store contract has no staleness signal — `get()` returns stale values on purpose — so
     * single-flight coordination asks here instead.
     */
    public function isStale(string $key): bool
    {
        $entry = $this->readEntry($key);

        return $entry !== null && time() > $entry['fresh'];
    }
    public function invalidateTags(array $tags): void
    {
        foreach ($tags as $tag) {
            CacheKey::assertValid($tag);

            $path = $this->tagPath($tag);
            $this->ensureDirectory(dirname($path));

            // Monotonic: at least one more than what is on disk, and never behind wall-clock time.
            // Two processes invalidating the same tag can otherwise read the same version and write
            // the same successor, losing one increment — and an entry written between them would
            // then survive an invalidation that was supposed to retire it.
            $next = max($this->tagVersion($tag) + 1, time());

            $this->writeAtomically($path, (string) json_encode(['v' => $next], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * The current version of a tag, exposed so operators and tests can watch it advance.
     */
    public function tagVersionOf(string $tag): int
    {
        return $this->tagVersion($tag);
    }

    /**
     * Remove every entry and tag file. An adapter extra rather than part of the contract: callers
     * should invalidate tags, and a durable store has no cheap equivalent.
     */
    public function clear(): void
    {
        foreach ([$this->directory, $this->directory . DIRECTORY_SEPARATOR . 'tags'] as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * @return array{value: mixed, fresh: int, stale: int, tags: array<string, int>}|null
     */
    private function readEntry(string $key): ?array
    {
        $path = $this->entryPath($key);

        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if (!is_string($contents)) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // A half-written or tampered file must not be fatal: drop it and report a miss.
            @unlink($path);

            return null;
        }

        if (!is_array($decoded) || !isset($decoded['fresh'], $decoded['stale']) || !array_key_exists('value', $decoded)) {
            @unlink($path);

            return null;
        }

        $fresh = is_int($decoded['fresh']) ? $decoded['fresh'] : 0;
        $stale = is_int($decoded['stale']) ? $decoded['stale'] : 0;

        if (time() > $stale) {
            @unlink($path);

            return null;
        }

        /** @var array<string, mixed> $storedTags */
        $storedTags = is_array($decoded['tags'] ?? null) ? $decoded['tags'] : [];

        foreach ($storedTags as $tag => $version) {
            if (!is_int($version)) {
                continue;
            }

            if ($this->tagVersion($tag) !== $version) {
                return null;
            }
        }

        return ['value' => $decoded['value'], 'fresh' => $fresh, 'stale' => $stale, 'tags' => []];
    }

    private function tagVersion(string $tag): int
    {
        $path = $this->tagPath($tag);

        if (!is_file($path)) {
            return 0;
        }

        $contents = @file_get_contents($path);

        if (!is_string($contents)) {
            return 0;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($contents, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 0;
        }

        return is_array($decoded) && is_int($decoded['v'] ?? null) ? $decoded['v'] : 0;
    }

    private function writeAtomically(string $path, string $contents): bool
    {
        $directory = dirname($path);
        $this->ensureDirectory($directory);

        $temporary = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(6)) . self::TEMP_SUFFIX;

        if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
            return false;
        }

        @chmod($temporary, $this->fileMode);

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            return false;
        }

        @chmod($path, $this->fileMode);

        return true;
    }

    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        @mkdir($directory, $this->directoryMode, true);
    }

    private function entryPath(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . self::ENTRY_SUFFIX;
    }

    private function tagPath(string $tag): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'tags' . DIRECTORY_SEPARATOR . hash('sha256', $tag) . self::ENTRY_SUFFIX;
    }

    private function assertStorable(mixed $value): void
    {
        if ($value === null || is_scalar($value)) {
            return;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                $this->assertStorable($item);
            }

            return;
        }

        throw new InvalidArgumentException(sprintf(
            'A cache entry may hold only scalars, null and arrays; %s cannot be stored.',
            get_debug_type($value)
        ));
    }
}
