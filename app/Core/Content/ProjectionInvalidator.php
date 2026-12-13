<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Content;

use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;

/**
 * Turns one `ResourceChange` into exactly the tags it affects.
 *
 * The rule: invalidate the resource, every locale the change names, and the visibility the resource is
 * leaving when it stopped being public. Nothing else — an invalidation that flushes the locale tag for
 * an unrelated page makes every reader pay for a change they cannot see.
 *
 * The pointer is invalidated by the same tags, so a warm read that follows a publish resolves a new
 * revision hash and misses the stale projection rather than serving it.
 */
final class ProjectionInvalidator
{
    public function __construct(
        private readonly TaggedCache $cache,
    ) {
    }

    /**
     * @return list<string> The tags invalidated, for the caller's log or test.
     */
    public function invalidate(ResourceChange $change): array
    {
        $tags = $this->tagsFor($change);

        if ($tags !== []) {
            $this->cache->invalidateTags($tags);
        }

        return $tags;
    }

    /**
     * @return list<string>
     */
    public function tagsFor(ResourceChange $change): array
    {
        $tags = [$change->resourceType . ':' . $change->resourceId];

        foreach ($change->locales as $locale) {
            if ($locale !== '') {
                $tags[] = 'locale:' . $locale;
            }
        }

        if ($change->becameNonPublic) {
            // The page that used to be public must stop being served from the public visibility tag.
            $tags[] = 'visibility:public';
        }

        return array_values(array_unique($tags));
    }
}
