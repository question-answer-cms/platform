<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Core\Cache\ArtifactRegistry;
use QuestionAnswer\Core\Cache\ArtifactState;
use QuestionAnswer\Core\Cache\ResourceInvalidationBus;
use QuestionAnswer\Modules\Seo\SeoArtifactTagMap;
use RuntimeException;

/**
 * Verifies PERF-005 (ADR 0003 D5): a single invalidation bus mapping resource changes
 * to cache tags and artifact staleness (sitemap, feed, llms.txt, Markdown, social card),
 * per-locale scoping, failed-warm fallback leaving the previous artifact serving, and
 * SEC-D-04 immediate purge when a resource becomes non-public.
 */
final class InvalidationBusAndArtifactRegistryTest extends TestCase
{
    private function createTaggedCache(): TaggedCache
    {
        return new class () implements TaggedCache {
            /**
             * @var array<string, mixed>
             */
            public array $store = [];

            /**
             * @var list<list<string>>
             */
            public array $invalidatedBatches = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->store[$key] ?? $default;
            }

            public function set(string $key, mixed $value, int $ttlSeconds): bool
            {
                $this->store[$key] = $value;

                return true;
            }

            public function delete(string $key): bool
            {
                unset($this->store[$key]);

                return true;
            }

            public function has(string $key): bool
            {
                return array_key_exists($key, $this->store);
            }

            public function setWithTags(string $key, mixed $value, int $ttlSeconds, array $tags, int $staleSeconds = 0): bool
            {
                $this->store[$key] = $value;

                return true;
            }

            public function invalidateTags(array $tags): void
            {
                $this->invalidatedBatches[] = $tags;
            }
        };
    }

    private function registerAllArtifacts(ArtifactRegistry $registry): void
    {
        $registry->register(
            id: 'sitemap:questions:en',
            kind: ArtifactState::KIND_SITEMAP,
            tags: SeoArtifactTagMap::sitemapTags('question', 'en'),
            initialRevision: 'rev-1',
            initialPayload: '<urlset>en-v1</urlset>',
            locale: 'en',
        );
        $registry->register(
            id: 'sitemap:questions:de',
            kind: ArtifactState::KIND_SITEMAP,
            tags: SeoArtifactTagMap::sitemapTags('question', 'de'),
            initialRevision: 'rev-1',
            initialPayload: '<urlset>de-v1</urlset>',
            locale: 'de',
        );
        $registry->register(
            id: 'feed:atom:en',
            kind: ArtifactState::KIND_FEED,
            tags: SeoArtifactTagMap::feedTags('en'),
            initialRevision: 'rev-1',
            initialPayload: '<feed>en-v1</feed>',
            locale: 'en',
        );
        $registry->register(
            id: 'feed:atom:de',
            kind: ArtifactState::KIND_FEED,
            tags: SeoArtifactTagMap::feedTags('de'),
            initialRevision: 'rev-1',
            initialPayload: '<feed>de-v1</feed>',
            locale: 'de',
        );
        $registry->register(
            id: 'llms:root',
            kind: ArtifactState::KIND_LLMS,
            tags: SeoArtifactTagMap::llmsTxtTags(),
            initialRevision: 'rev-1',
            initialPayload: '# QuestionAnswer CMS',
        );
        $registry->register(
            id: 'markdown:question:42:en',
            kind: ArtifactState::KIND_MARKDOWN,
            tags: SeoArtifactTagMap::markdownTags('question', '42', 'en'),
            initialRevision: 'rev-1',
            initialPayload: '# Q42 EN v1',
            locale: 'en',
            purgeOnHide: true,
        );
        $registry->register(
            id: 'markdown:question:42:de',
            kind: ArtifactState::KIND_MARKDOWN,
            tags: SeoArtifactTagMap::markdownTags('question', '42', 'de'),
            initialRevision: 'rev-1',
            initialPayload: '# Q42 DE v1',
            locale: 'de',
            purgeOnHide: true,
        );
        $registry->register(
            id: 'og:question:42',
            kind: ArtifactState::KIND_SOCIAL_CARD,
            tags: SeoArtifactTagMap::socialCardTags('question', '42'),
            initialRevision: 'rev-1',
            initialPayload: '/og/questions/42/rev-1.png',
            purgeOnHide: true,
        );
    }

    public function testInvalidationBusMapsChangeToTagsAndResolvesStalenessPerLocale(): void
    {
        $cache = $this->createTaggedCache();
        $registry = new ArtifactRegistry();
        $this->registerAllArtifacts($registry);

        $dispatcher = new class () implements JobDispatcher {
            /**
             * @var list<Job>
             */
            public array $jobs = [];

            public function dispatch(Job $job): string
            {
                $this->jobs[] = $job;

                return 'job-' . count($this->jobs);
            }
        };

        $bus = new ResourceInvalidationBus($cache, $registry, $dispatcher);

        $bus->publish(new ResourceChange(
            resourceType: 'question',
            resourceId: '42',
            locales: ['en'],
            changedFields: ['title', 'body'],
            becameNonPublic: false,
        ));

        // Affected English + global/resource artifacts are marked stale.
        self::assertTrue($registry->isStale('sitemap:questions:en'));
        self::assertTrue($registry->isStale('feed:atom:en'));
        self::assertTrue($registry->isStale('llms:root'));
        self::assertTrue($registry->isStale('markdown:question:42:en'));
        self::assertTrue($registry->isStale('og:question:42'));

        // Unaffected German artifacts remain fresh (per-locale invalidation, no global flush).
        self::assertFalse($registry->isStale('sitemap:questions:de'));
        self::assertFalse($registry->isStale('feed:atom:de'));
        self::assertFalse($registry->isStale('markdown:question:42:de'));

        // Warm jobs enqueued for all 5 affected artifacts at normal priority.
        self::assertCount(5, $dispatcher->jobs);
        self::assertSame(ResourceInvalidationBus::WARM_JOB_TYPE, $dispatcher->jobs[0]->type);
        self::assertSame(Job::PRIORITY_NORMAL, $dispatcher->jobs[0]->priority);
    }

    public function testFailedWarmLeavesPreviousArtifactServingAndSubsequentWarmPromotes(): void
    {
        $cache = $this->createTaggedCache();
        $registry = new ArtifactRegistry();
        $this->registerAllArtifacts($registry);

        $bus = new ResourceInvalidationBus($cache, $registry);
        $bus->publish(new ResourceChange('question', '42', ['en']));

        self::assertTrue($registry->isStale('sitemap:questions:en'));

        // Failed warm keeps previous artifact serving untouched.
        $warmed = $registry->warm('sitemap:questions:en', static function (): array {
            throw new RuntimeException('Transient database timeout during sitemap build');
        });

        self::assertFalse($warmed);
        self::assertTrue($registry->isStale('sitemap:questions:en'));

        $serving = $registry->serving('sitemap:questions:en');
        self::assertNotNull($serving);
        self::assertSame('rev-1', $serving->revision);
        self::assertSame('<urlset>en-v1</urlset>', $serving->payload);
        self::assertSame('Transient database timeout during sitemap build', $serving->lastError);

        // Subsequent warm promotes the new revision cleanly.
        $promoted = $registry->warm('sitemap:questions:en', static fn (): array => [
            'revision' => 'rev-2',
            'payload' => '<urlset>en-v2</urlset>',
        ]);

        self::assertTrue($promoted);
        self::assertFalse($registry->isStale('sitemap:questions:en'));

        $updated = $registry->serving('sitemap:questions:en');
        self::assertNotNull($updated);
        self::assertSame('rev-2', $updated->revision);
        self::assertSame('<urlset>en-v2</urlset>', $updated->payload);
        self::assertNull($updated->lastError);
    }

    public function testBecameNonPublicPurgesResourceArtifactsImmediatelyAndPrioritizesAggregateRebuilds(): void
    {
        $cache = $this->createTaggedCache();
        $registry = new ArtifactRegistry();
        $this->registerAllArtifacts($registry);

        $dispatcher = new class () implements JobDispatcher {
            /**
             * @var list<Job>
             */
            public array $jobs = [];

            public function dispatch(Job $job): string
            {
                $this->jobs[] = $job;

                return 'job-' . count($this->jobs);
            }
        };

        $bus = new ResourceInvalidationBus($cache, $registry, $dispatcher);

        $bus->publish(new ResourceChange(
            resourceType: 'question',
            resourceId: '42',
            locales: ['en'],
            changedFields: ['visibility'],
            becameNonPublic: true,
        ));

        // Resource-scoped artifacts (Markdown & social card) are purged immediately: never served stale (SEC-D-04).
        self::assertNull($registry->serving('markdown:question:42:en'));
        self::assertNull($registry->serving('og:question:42'));

        // Aggregate artifacts (sitemap, feed, llms.txt) are marked stale and enqueued at PRIORITY_HIGH.
        self::assertCount(3, $dispatcher->jobs);

        foreach ($dispatcher->jobs as $job) {
            self::assertSame(Job::PRIORITY_HIGH, $job->priority);
        }
    }
}
