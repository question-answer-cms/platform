<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\ReadProjection;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Core\Content\ProjectionCache;
use QuestionAnswer\Core\Content\ProjectionInvalidator;
use QuestionAnswer\Core\Content\ProjectionRenderer;
use QuestionAnswer\Core\Content\Representation;
use QuestionAnswer\Core\Database\InMemoryQueryProfiler;
use QuestionAnswer\Tests\Support\Cache\RecordingTaggedCache;

#[CoversClass(ProjectionRenderer::class)]
#[CoversClass(ProjectionCache::class)]
#[CoversClass(ProjectionInvalidator::class)]
#[CoversClass(Representation::class)]
final class ProjectionTest extends TestCase
{
    private function document(string $revisionHash = 'rev-1', ?Visibility $visibility = null): DocumentModel
    {
        return new DocumentModel(
            resourceType: 'question',
            resourceId: '42',
            locale: 'en',
            slug: 'how-do-i-reset-my-password',
            title: 'How do I <reset> my password?',
            blocks: [
                new ContentBlock('paragraph', ['text' => 'Use the link & follow it.']),
                new ContentBlock('heading', ['text' => 'Steps']),
                new ContentBlock('list', ['items' => ['Open the page', 'Click reset']]),
            ],
            visibility: $visibility ?? Visibility::PUBLIC,
            revisionHash: $revisionHash,
            updatedAt: '2026-12-12T10:00:00Z',
            authorName: 'Ada Lovelace',
            sources: ['https://example.com/help'],
        );
    }

    private function projection(string $revisionHash = 'rev-1'): ReadProjection
    {
        return new ReadProjection(
            document: $this->document($revisionHash),
            publishedLocales: ['en', 'de'],
            metadata: ['baseUrl' => 'https://example.com', 'acceptedAnswerId' => '7'],
        );
    }

    public function testHtmlIsEscaped(): void
    {
        $html = (new ProjectionRenderer())->render($this->projection(), Representation::Html);

        self::assertStringNotContainsString('<reset>', $html);
        self::assertStringContainsString('&lt;reset&gt;', $html);
        self::assertStringContainsString('&amp;', $html);
        self::assertStringContainsString('<h2>Steps</h2>', $html);
        self::assertStringContainsString('<li>Open the page</li>', $html);
    }

    public function testMarkdownCarriesTheTitleAndBlocks(): void
    {
        $markdown = (new ProjectionRenderer())->render($this->projection(), Representation::Markdown);

        self::assertStringStartsWith('# ', $markdown);
        self::assertStringContainsString('## Steps', $markdown);
        self::assertStringContainsString('- Open the page', $markdown);
        self::assertStringContainsString('<https://example.com/help>', $markdown);
    }

    public function testJsonLdIsValidAndCarriesTheQuestion(): void
    {
        $json = (new ProjectionRenderer())->render($this->projection(), Representation::JsonLd);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

        self::assertSame('Question', $decoded['@type']);
        self::assertSame('en', $decoded['inLanguage']);
        self::assertSame('https://example.com/en/question/how-do-i-reset-my-password', $decoded['url']);
        self::assertSame('Ada Lovelace', $decoded['author']['name']);
        self::assertSame('7', $decoded['acceptedAnswer']['identifier']);
    }

    public function testTheFeedIsWellFormedXml(): void
    {
        $feed = (new ProjectionRenderer())->render($this->projection(), Representation::Feed);

        $xml = simplexml_load_string($feed);

        self::assertNotFalse($xml);
        self::assertSame('feed', $xml->getName());
    }

    public function testTheSitemapContainsTheCanonicalUrl(): void
    {
        $sitemap = (new ProjectionRenderer())->render($this->projection(), Representation::Sitemap);

        $xml = simplexml_load_string($sitemap);

        self::assertNotFalse($xml);
        self::assertStringContainsString('https://example.com/en/question/how-do-i-reset-my-password', $sitemap);
    }

    public function testEveryRepresentationComesFromTheSameProjection(): void
    {
        $renderer = new ProjectionRenderer();
        $projection = $this->projection();

        foreach (Representation::cases() as $representation) {
            $output = $renderer->render($projection, $representation);

            self::assertNotSame('', $output, $representation->value);

            // Every surface names the same resource; that is what sharing one projection buys. A
            // sitemap carries the URL rather than the title.
            self::assertStringContainsString(
                $representation === Representation::Sitemap ? 'how-do-i-reset-my-password' : 'How do I',
                $output,
                $representation->value
            );
        }
    }
    public function testAMissBuildsAndAHitDoesNot(): void
    {
        $cache = new RecordingTaggedCache();
        $projectionCache = new ProjectionCache($cache);
        $builds = 0;

        $build = function (string $hash) use (&$builds): ReadProjection {
            $builds++;

            return $this->projection($hash);
        };

        $first = $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', $build);
        $second = $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', $build);

        self::assertSame(1, $builds, 'the second read must come from the cache');
        self::assertSame($first->document->revisionHash, $second->document->revisionHash);
    }

    public function testTheProjectionKeyMatchesTheContractKey(): void
    {
        $projectionCache = new ProjectionCache(new RecordingTaggedCache());
        $projection = $this->projection();

        self::assertSame($projection->cacheKey(), $projectionCache->projectionKey('question', '42', 'en', Visibility::PUBLIC, 'rev-1'));
    }

    public function testThePointerIsTaggedWithResourceLocaleAndVisibility(): void
    {
        $cache = new RecordingTaggedCache();
        (new ProjectionCache($cache))->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', fn (): ReadProjection => $this->projection());

        $pointerKey = (new ProjectionCache($cache))->pointerKey('question', '42', 'en', Visibility::PUBLIC);

        self::assertContains($pointerKey, $cache->written);
    }

    public function testAPublishInvalidatesOnlyTheAffectedTags(): void
    {
        $cache = new RecordingTaggedCache();
        $invalidator = new ProjectionInvalidator($cache);

        $tags = $invalidator->invalidate(
            new ResourceChange(resourceType: 'question', resourceId: '42', locales: ['en'], changedFields: ['body'])
        );

        self::assertSame(['question:42', 'locale:en'], $tags);
        self::assertNotContains('locale:de', $tags, 'an unrelated locale must stay warm');
        self::assertNotContains('visibility:public', $tags);
    }

    public function testAPublicationThatStopsBeingPublicAlsoInvalidatesThePublicTag(): void
    {
        $cache = new RecordingTaggedCache();

        $tags = (new ProjectionInvalidator($cache))->invalidate(
            new ResourceChange(resourceType: 'question', resourceId: '42', locales: ['en'], becameNonPublic: true)
        );

        self::assertContains('visibility:public', $tags);
    }

    public function testInvalidationForcesARebuild(): void
    {
        $cache = new RecordingTaggedCache();
        $projectionCache = new ProjectionCache($cache);
        $builds = 0;

        $build = function (string $hash) use (&$builds): ReadProjection {
            $builds++;

            return $this->projection($hash);
        };

        $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', $build);
        $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', $build);

        (new ProjectionInvalidator($cache))->invalidate(
            new ResourceChange(resourceType: 'question', resourceId: '42', locales: ['en'])
        );

        $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-2', $build);

        self::assertSame(2, $builds, 'a publish must produce a new revision hash and a rebuild');
    }

    public function testAWarmReadIssuesNoQueries(): void
    {
        $cache = new RecordingTaggedCache();
        $projectionCache = new ProjectionCache($cache);
        $profiler = new InMemoryQueryProfiler();

        // The builder is where database work lives; a hit must never call it.
        $build = function (string $hash) use ($profiler): ReadProjection {
            $profiler->record('SELECT * FROM content_nodes WHERE id = 42', 1.0);

            return $this->projection($hash);
        };

        $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', $build);
        $coldQueries = $profiler->queryCount();

        $projectionCache->remember('question', '42', 'en', Visibility::PUBLIC, 'rev-1', $build);

        self::assertSame(1, $coldQueries, 'the cold read built once');
        self::assertSame(1, $profiler->queryCount(), 'the warm read must not query');
    }

    public function testAVisibilityChangeUsesADifferentKey(): void
    {
        $cache = new RecordingTaggedCache();
        $projectionCache = new ProjectionCache($cache);

        $public = $projectionCache->projectionKey('question', '42', 'en', Visibility::PUBLIC, 'rev-1');
        $private = $projectionCache->projectionKey('question', '42', 'en', Visibility::PRIVATE, 'rev-1');

        self::assertNotSame($public, $private, 'visibility is part of the key');
    }
}
