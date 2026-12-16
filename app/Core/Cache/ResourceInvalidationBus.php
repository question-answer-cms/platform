<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Logging\Logger;
use Throwable;

/**
 * Single invalidation bus mapping a ResourceChange to coarse cache tags,
 * artifact registry staleness, and bounded warm jobs (PERF-005, ADR 0003 D5).
 *
 * When `$change->becameNonPublic` is true, cache tags invalidate synchronously,
 * resource-scoped artifacts purge immediately without serving stale (SEC-D-04),
 * and aggregate artifact rebuilds enqueue at `Job::PRIORITY_HIGH`.
 */
final class ResourceInvalidationBus implements InvalidationBus
{
    public const WARM_JOB_TYPE = 'seo.artifact.warm';

    public function __construct(
        private readonly TaggedCache $cache,
        private readonly ArtifactRegistry $registry,
        private readonly ?JobDispatcher $dispatcher = null,
        private readonly ?Logger $logger = null,
    ) {
    }

    public function publish(ResourceChange $change): void
    {
        $tags = $this->tagsForChange($change);

        $this->cache->invalidateTags($tags);
        $affectedArtifacts = $this->registry->markStaleByTags($tags, $change->becameNonPublic);

        if ($this->dispatcher === null || $affectedArtifacts === []) {
            return;
        }

        $priority = $change->becameNonPublic ? Job::PRIORITY_HIGH : Job::PRIORITY_NORMAL;

        foreach ($affectedArtifacts as $artifactId) {
            $state = $this->registry->state($artifactId);

            if ($state !== null && $state->purged) {
                // Resource is no longer public; do not re-warm a purged resource artifact.
                continue;
            }

            try {
                $this->dispatcher->dispatch(new Job(
                    type: self::WARM_JOB_TYPE,
                    payload: [
                        'artifact_id' => $artifactId,
                        'resource_type' => $change->resourceType,
                        'resource_id' => $change->resourceId,
                    ],
                    priority: $priority,
                    delaySec: 0,
                    maxAttempts: 5,
                ));
            } catch (Throwable $exception) {
                $this->logger?->warning('Artifact warm job dispatch failed without blocking invalidation.', [
                    'artifact_id' => $artifactId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * Deterministically map a ResourceChange to affected coarse cache and artifact tags.
     *
     * Invalidation is scoped to the affected locales rather than flushing all locales globally.
     *
     * @return list<string>
     */
    public function tagsForChange(ResourceChange $change): array
    {
        $type = strtolower(trim($change->resourceType));
        $id = trim($change->resourceId);

        $tags = [
            sprintf('%s:%s', $type, $id),
            sprintf('%s:list', $type),
            'artifact:llms',
            sprintf('artifact:social_card:%s:%s', $type, $id),
        ];

        $locales = $change->locales !== [] ? $change->locales : ['default'];

        foreach ($locales as $locale) {
            $cleanLocale = strtolower(trim($locale));

            if ($cleanLocale === '') {
                continue;
            }

            $tags[] = sprintf('locale:%s', $cleanLocale);
            $tags[] = sprintf('%s:%s:locale:%s', $type, $id, $cleanLocale);
            $tags[] = sprintf('artifact:sitemap:%s:%s', $type, $cleanLocale);
            $tags[] = sprintf('artifact:feed:%s', $cleanLocale);
            $tags[] = sprintf('artifact:markdown:%s:%s:%s', $type, $id, $cleanLocale);
        }

        return array_values(array_unique($tags));
    }
}
