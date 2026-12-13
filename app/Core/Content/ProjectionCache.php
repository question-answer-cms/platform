<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Content;

use Closure;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Content\ReadProjection;
use QuestionAnswer\Contracts\Content\Visibility;

/**
 * One cached projection per resource and locale, plus the pointer that makes a warm read free.
 *
 * The pointer is the trick that keeps a warm read query-free: the projection key needs the current
 * revision hash, so without the pointer a reader would have to load the resource to learn what to look
 * up. Instead a tiny entry holds `type:id:locale:visibility → revisionHash`, is invalidated by tag when
 * any of them changes, and is read with a single cache get.
 *
 * An entry is tagged with its resource, its locale and its visibility, so a publish invalidates the
 * question *and* the locale listing *and* nothing else — an invalidation that flushes the world is not
 * surgical, and a page that was never affected being cold is a performance bug users feel.
 */
final class ProjectionCache
{
    public function __construct(
        private readonly TaggedCache $cache,
        private readonly int $schemaVersion = 1,
        private readonly int $ttlSeconds = 3600,
    ) {
    }

    public function pointerKey(string $resourceType, string $resourceId, string $locale, Visibility $visibility): string
    {
        return sprintf('ptr:v%d:%s:%s:%s:%s', $this->schemaVersion, $resourceType, $resourceId, $locale, $visibility->value);
    }

    public function revisionHashFor(string $resourceType, string $resourceId, string $locale, Visibility $visibility): ?string
    {
        $value = $this->cache->get($this->pointerKey($resourceType, $resourceId, $locale, $visibility));

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function rememberPointer(string $resourceType, string $resourceId, string $locale, Visibility $visibility, string $revisionHash): void
    {
        $this->cache->setWithTags(
            $this->pointerKey($resourceType, $resourceId, $locale, $visibility),
            $revisionHash,
            $this->ttlSeconds,
            $this->tags($resourceType, $resourceId, $locale, $visibility),
        );
    }

    /**
     * @param Closure(string): ReadProjection $build Receives the resolved revision hash.
     */
    public function remember(
        string $resourceType,
        string $resourceId,
        string $locale,
        Visibility $visibility,
        string $revisionHash,
        Closure $build,
    ): ReadProjection {
        $pointerHash = $this->revisionHashFor($resourceType, $resourceId, $locale, $visibility);

        if ($pointerHash !== $revisionHash) {
            $this->rememberPointer($resourceType, $resourceId, $locale, $visibility, $revisionHash);
        }

        $key = $this->projectionKey($resourceType, $resourceId, $locale, $visibility, $revisionHash);
        $cached = $this->cache->get($key);

        if ($cached instanceof ReadProjection) {
            return $cached;
        }

        $projection = $build($revisionHash);

        $this->cache->setWithTags($key, $projection, $this->ttlSeconds, $this->tags($resourceType, $resourceId, $locale, $visibility));

        return $projection;
    }

    /**
     * The projection key, built the way `ReadProjection::cacheKey()` builds it so the two cannot
     * disagree about what identifies an entry.
     */
    public function projectionKey(string $resourceType, string $resourceId, string $locale, Visibility $visibility, string $revisionHash): string
    {
        return sprintf(
            'proj:v%d:%s:%s:%s:%s:%s',
            $this->schemaVersion,
            $resourceType,
            $resourceId,
            $locale,
            $revisionHash,
            $visibility->value,
        );
    }

    /**
     * @return list<string>
     */
    public function tags(string $resourceType, string $resourceId, string $locale, Visibility $visibility): array
    {
        return [
            $resourceType . ':' . $resourceId,
            'locale:' . $locale,
            'visibility:' . $visibility->value,
        ];
    }
}
