<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Modules\Seo\OpenGraphBuilder;
use QuestionAnswer\Modules\Seo\SocialCardGenerator;

/**
 * Verifies SEO-004 (ADR 0002 D7): required Open Graph properties, locale alternates,
 * question article timestamps, 1200x630 PNG cards cached by revision and served immutable,
 * default card fallback when image generation is unavailable, and SEC-D-04 refusal.
 */
final class OpenGraphAndSocialCardsTest extends TestCase
{
    private const BASE_URL = 'https://qa.example.com';

    private string $cacheDir = '';

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/qa-seo-004-' . bin2hex(random_bytes(8));
        mkdir($this->cacheDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->cacheDir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $dir . DIRECTORY_SEPARATOR . $entry;

                if (is_dir($path)) {
                    $this->removeDirectory($path);
                } elseif (is_file($path)) {
                    unlink($path);
                }
            }
        }

        rmdir($dir);
    }

    private function defaultCardPath(): string
    {
        return dirname(__DIR__, 3) . '/public/assets/og-default.png';
    }

    public function testDefaultSocialCardAssetIsValid1200x630PngUnderLimit(): void
    {
        $path = $this->defaultCardPath();
        self::assertFileExists($path);

        $size = filesize($path);
        self::assertIsInt($size);
        self::assertGreaterThan(0, $size);
        self::assertLessThan(SocialCardGenerator::MAX_BYTES, $size);

        $info = getimagesize($path);
        self::assertIsArray($info);
        self::assertSame(1200, $info[0]);
        self::assertSame(630, $info[1]);
        self::assertSame('image/png', $info['mime']);
    }

    public function testQuestionEmitsRequiredOgPropertiesLocaleAlternatesArticleTimestampsAndTwitterCard(): void
    {
        $cards = new SocialCardGenerator(
            baseUrl: self::BASE_URL,
            cacheDir: $this->cacheDir,
            defaultCardFilePath: $this->defaultCardPath(),
            enabled: true,
            gdAvailable: true,
        );

        $builder = new OpenGraphBuilder($cards, 'QuestionAnswer CMS', '@qacms');

        $meta = $builder->forQuestion(
            questionId: '42',
            revision: 'rev-20261216',
            title: 'How to configure <b>OPcache</b> on shared hosting?',
            description: 'Step-by-step guide to OPcache tuning without root access.',
            canonicalUrl: 'https://qa.example.com/questions/configure-opcache',
            locale: 'en-US',
            publishedLocales: ['en-US', 'de-DE', 'ar'],
            publishedTime: '2026-12-10T08:00:00Z',
            modifiedTime: '2026-12-15T12:30:00Z',
            visibility: Visibility::PUBLIC,
            authorName: 'Ada Example',
            section: 'Performance',
            tags: ['php', 'opcache'],
        );

        self::assertFalse($meta->usingDefaultCard);
        self::assertSame('https://qa.example.com/og/questions/42/rev-20261216.png', $meta->imageUrl);

        $html = $meta->toHtml();
        self::assertStringContainsString('<meta property="og:title" content="How to configure OPcache on shared hosting?">', $html);
        self::assertStringContainsString('<meta property="og:type" content="article">', $html);
        self::assertStringContainsString('<meta property="og:url" content="https://qa.example.com/questions/configure-opcache">', $html);
        self::assertStringContainsString('<meta property="og:image" content="https://qa.example.com/og/questions/42/rev-20261216.png">', $html);
        self::assertStringContainsString('<meta property="og:image:width" content="1200">', $html);
        self::assertStringContainsString('<meta property="og:image:height" content="630">', $html);
        self::assertStringContainsString('<meta property="og:image:type" content="image/png">', $html);
        self::assertStringContainsString('<meta property="og:site_name" content="QuestionAnswer CMS">', $html);
        self::assertStringContainsString('<meta property="og:locale" content="en_US">', $html);
        self::assertStringContainsString('<meta property="og:locale:alternate" content="de_DE">', $html);
        self::assertStringContainsString('<meta property="og:locale:alternate" content="ar">', $html);
        self::assertStringContainsString('<meta property="article:published_time" content="2026-12-10T08:00:00Z">', $html);
        self::assertStringContainsString('<meta property="article:modified_time" content="2026-12-15T12:30:00Z">', $html);
        self::assertStringContainsString('<meta property="article:section" content="Performance">', $html);
        self::assertStringContainsString('<meta property="article:tag" content="opcache">', $html);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        self::assertStringContainsString('<meta name="twitter:site" content="@qacms">', $html);
    }

    public function testGeneratedCardIs1200x630CachedByRevisionAndServedImmutable(): void
    {
        $renderCalls = 0;
        $defaultBytes = file_get_contents($this->defaultCardPath());
        self::assertIsString($defaultBytes);

        // Use real GD when available on the host; otherwise use a deterministic 1200x630 PNG renderer.
        $customRenderer = extension_loaded('gd')
            ? null
            : static function (string $title, string $site, ?string $topic) use (&$renderCalls, $defaultBytes): string {
                $renderCalls++;

                return $defaultBytes;
            };

        $cards = new SocialCardGenerator(
            baseUrl: self::BASE_URL,
            cacheDir: $this->cacheDir,
            defaultCardFilePath: $this->defaultCardPath(),
            enabled: true,
            gdAvailable: true,
            customRenderer: $customRenderer,
        );

        $pathFirst = $cards->ensureCard('42', 'rev1', 'How to tune OPcache?', 'QuestionAnswer CMS', 'Performance');
        self::assertFileExists($pathFirst);

        $info = getimagesize($pathFirst);
        self::assertIsArray($info);
        self::assertSame(1200, $info[0]);
        self::assertSame(630, $info[1]);
        self::assertSame('image/png', $info['mime']);

        $mtimeBefore = filemtime($pathFirst);

        // Second call for same revision hits the revision cache without regenerating.
        $pathSecond = $cards->ensureCard('42', 'rev1', 'How to tune OPcache?', 'QuestionAnswer CMS', 'Performance');
        self::assertSame($pathFirst, $pathSecond);
        self::assertSame($mtimeBefore, filemtime($pathSecond));

        if ($customRenderer !== null) {
            self::assertSame(1, $renderCalls);
        }

        // New revision produces a distinct cached card file.
        $pathRev2 = $cards->ensureCard('42', 'rev2', 'Updated title', 'QuestionAnswer CMS', 'Performance');
        self::assertNotSame($pathFirst, $pathRev2);
        self::assertFileExists($pathRev2);

        $response = $cards->toResponse($pathFirst, immutable: true);
        self::assertSame(200, $response->status);
        self::assertSame('image/png', $response->headers['Content-Type']);
        self::assertSame('public, max-age=31536000, immutable', $response->headers['Cache-Control']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        self::assertArrayHasKey('ETag', $response->headers);
    }

    public function testDefaultCardIsUsedWhenImageGenerationIsUnavailableOrDisabled(): void
    {
        $unavailable = new SocialCardGenerator(
            baseUrl: self::BASE_URL,
            cacheDir: $this->cacheDir,
            defaultCardFilePath: $this->defaultCardPath(),
            enabled: true,
            gdAvailable: false,
        );

        self::assertFalse($unavailable->isGenerationAvailable());
        self::assertSame('https://qa.example.com/assets/og-default.png', $unavailable->cardUrlForRevision('42', 'rev1'));
        self::assertSame($this->defaultCardPath(), $unavailable->ensureCard('42', 'rev1', 'Title', 'Site'));

        $builder = new OpenGraphBuilder($unavailable, 'QuestionAnswer CMS');
        $meta = $builder->forQuestion(
            questionId: '42',
            revision: 'rev1',
            title: 'Fallback test',
            description: 'Testing fallback card.',
            canonicalUrl: 'https://qa.example.com/questions/fallback-test',
            locale: 'en',
            publishedLocales: ['en'],
            publishedTime: '2026-12-10T08:00:00Z',
            modifiedTime: '2026-12-15T12:30:00Z',
            visibility: Visibility::PUBLIC,
        );

        self::assertTrue($meta->usingDefaultCard);
        self::assertSame('https://qa.example.com/assets/og-default.png', $meta->imageUrl);
    }

    /**
     * @return iterable<string, array{Visibility}>
     */
    public static function nonPublicVisibilityProvider(): iterable
    {
        yield 'draft' => [Visibility::DRAFT];
        yield 'private' => [Visibility::PRIVATE];
        yield 'moderated' => [Visibility::MODERATED];
        yield 'deleted' => [Visibility::DELETED];
    }

    #[DataProvider('nonPublicVisibilityProvider')]
    public function testRefusesNonPublicQuestionFailClosed(Visibility $visibility): void
    {
        $cards = new SocialCardGenerator(
            baseUrl: self::BASE_URL,
            cacheDir: $this->cacheDir,
            defaultCardFilePath: $this->defaultCardPath(),
            gdAvailable: false,
        );
        $builder = new OpenGraphBuilder($cards, 'QuestionAnswer CMS');

        $this->expectException(InvalidArgumentException::class);
        $builder->forQuestion(
            questionId: '42',
            revision: 'rev1',
            title: 'Secret',
            description: 'Hidden',
            canonicalUrl: 'https://qa.example.com/questions/secret',
            locale: 'en',
            publishedLocales: ['en'],
            publishedTime: '2026-12-10T08:00:00Z',
            modifiedTime: '2026-12-15T12:30:00Z',
            visibility: $visibility,
        );
    }

    public function testRejectsPathTraversalInCardIdentifiers(): void
    {
        $cards = new SocialCardGenerator(
            baseUrl: self::BASE_URL,
            cacheDir: $this->cacheDir,
            defaultCardFilePath: $this->defaultCardPath(),
            gdAvailable: false,
        );

        $this->expectException(InvalidArgumentException::class);
        $cards->cardUrlForRevision('../etc', 'rev1');
    }
}
