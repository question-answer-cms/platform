<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use InvalidArgumentException;
use Throwable;

/**
 * Tracks staleness and atomic promotion for generated SEO/agent artifacts
 * (sitemaps, feeds, llms.txt, Markdown, and social cards) (PERF-005, ADR 0003 D5).
 *
 * Guarantees:
 * - A failed warm catches the error, records `lastError`, keeps the artifact marked
 *   stale, and leaves the previous artifact serving untouched.
 * - When a resource becomes non-public (`purgeImmediately: true`), resource-scoped
 *   artifacts (`purgeOnHide: true`) are purged immediately so hidden content is never
 *   served stale (SEC-D-04).
 */
final class ArtifactRegistry
{
    /**
     * @var array<string, ArtifactState>
     */
    private array $artifacts = [];

    /**
     * @param list<string> $tags Coarse invalidation tags this artifact depends on.
     *
     * @throws InvalidArgumentException When $id or $kind is empty.
     */
    public function register(
        string $id,
        string $kind,
        array $tags,
        string $initialRevision,
        string $initialPayload,
        ?string $locale = null,
        bool $purgeOnHide = false,
    ): void {
        if (trim($id) === '' || trim($kind) === '') {
            throw new InvalidArgumentException('Artifact id and kind must not be empty.');
        }

        $cleanTags = array_values(array_unique(array_filter(
            $tags,
            static fn (string $t): bool => trim($t) !== ''
        )));

        $this->artifacts[$id] = new ArtifactState(
            id: $id,
            kind: $kind,
            tags: $cleanTags,
            locale: $locale,
            revision: $initialRevision,
            payload: $initialPayload,
            stale: false,
            purged: false,
            purgeOnHide: $purgeOnHide,
        );
    }

    /**
     * Return the currently serving artifact state, or null if unknown or purged (SEC-D-04).
     */
    public function serving(string $id): ?ArtifactState
    {
        $state = $this->artifacts[$id] ?? null;

        if ($state === null || $state->purged) {
            return null;
        }

        return $state;
    }

    public function state(string $id): ?ArtifactState
    {
        return $this->artifacts[$id] ?? null;
    }

    public function isStale(string $id): bool
    {
        $state = $this->artifacts[$id] ?? null;

        return $state !== null && $state->stale;
    }

    /**
     * Mark every registered artifact matching any of `$tags` as stale.
     *
     * @param list<string> $tags
     *
     * @return list<string> IDs of affected artifacts.
     */
    public function markStaleByTags(array $tags, bool $purgeImmediately = false): array
    {
        if ($tags === []) {
            return [];
        }

        $tagLookup = array_fill_keys($tags, true);
        $affected = [];

        foreach ($this->artifacts as $id => $state) {
            foreach ($state->tags as $artifactTag) {
                if (isset($tagLookup[$artifactTag])) {
                    $this->artifacts[$id] = $state->withStale($purgeImmediately);
                    $affected[] = $id;
                    break;
                }
            }
        }

        return $affected;
    }

    /**
     * Attempt to warm an artifact atomically.
     *
     * If `$builder` throws, the previous artifact remains serving untouched and `false` is returned.
     *
     * @param callable(): array{revision: string, payload: string} $builder
     *
     * @throws InvalidArgumentException When the artifact ID is not registered.
     */
    public function warm(string $id, callable $builder): bool
    {
        if (!isset($this->artifacts[$id])) {
            throw new InvalidArgumentException(sprintf('Unknown artifact "%s".', $id));
        }

        $previous = $this->artifacts[$id];

        try {
            $built = $builder();
            $this->artifacts[$id] = $previous->withWarmed($built['revision'], $built['payload']);

            return true;
        } catch (Throwable $exception) {
            $this->artifacts[$id] = $previous->withWarmError($exception->getMessage());

            return false;
        }
    }

    /**
     * @return list<ArtifactState>
     */
    public function staleArtifacts(): array
    {
        $stale = [];

        foreach ($this->artifacts as $state) {
            if ($state->stale) {
                $stale[] = $state;
            }
        }

        return $stale;
    }
}
