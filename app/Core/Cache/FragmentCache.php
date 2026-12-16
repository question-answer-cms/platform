<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Hot fragment cache with honest keys (name, locale, theme, visibility), coarse tag
 * invalidation, and strictly opt-in stale-while-revalidate (PERF-009, ADR 0003 D4).
 *
 * Guarantees:
 * - Non-public visibility never enters the shared fragment cache and never serves stale (SEC-D-04).
 * - Stale-while-revalidate serves stale bytes ONLY when `$allowStaleWhileRevalidate === true`,
 *   `$staleSeconds > 0`, and the entry's tags have not been invalidated.
 * - Tag invalidation takes immediate effect regardless of `$staleSeconds`.
 */
final class FragmentCache
{
    public function __construct(
        private readonly TaggedVersionCache $cache,
    ) {
    }

    /**
     * Render or retrieve a cached hot fragment.
     *
     * @param list<string>           $tags
     * @param callable(): string     $render
     * @param (callable(): void)|null $onBackgroundRevalidate Optional callback invoked when serving stale.
     *
     * @throws InvalidArgumentException When $fragmentName, $locale, or $theme is empty.
     */
    public function remember(
        string $fragmentName,
        string $locale,
        string $theme,
        Visibility $visibility,
        array $tags,
        callable $render,
        int $ttlSeconds = 300,
        bool $allowStaleWhileRevalidate = false,
        int $staleSeconds = 0,
        ?callable $onBackgroundRevalidate = null,
    ): string {
        if (trim($fragmentName) === '' || trim($locale) === '' || trim($theme) === '') {
            throw new InvalidArgumentException('Fragment name, locale, and theme must not be empty.');
        }

        // Non-public content never enters shared fragment cache (SEC-D-04).
        if (!$visibility->isPublic()) {
            return $render();
        }

        $key = $this->cacheKey($fragmentName, $locale, $theme, $visibility);
        $entry = $this->cache->readEnvelope($key);

        if ($entry !== null && is_string($entry['value'])) {
            if ($entry['fresh']) {
                return $entry['value'];
            }

            if ($allowStaleWhileRevalidate && $staleSeconds > 0 && $entry['withinStaleWindow']) {
                if ($onBackgroundRevalidate !== null) {
                    $onBackgroundRevalidate();
                }

                return $entry['value'];
            }
        }

        $rendered = $render();
        $effectiveStale = $allowStaleWhileRevalidate ? max(0, $staleSeconds) : 0;
        $this->cache->setWithTags($key, $rendered, $ttlSeconds, $tags, $effectiveStale);

        return $rendered;
    }

    /**
     * @param list<string> $tags
     */
    public function invalidateTags(array $tags): void
    {
        $this->cache->invalidateTags($tags);
    }

    public function cacheKey(
        string $fragmentName,
        string $locale,
        string $theme,
        Visibility $visibility,
    ): string {
        return sprintf(
            'fragment:%s:%s:%s:%s',
            strtolower(trim($fragmentName)),
            strtolower(trim($locale)),
            strtolower(trim($theme)),
            $visibility->value,
        );
    }
}
