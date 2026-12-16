<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Seo;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Http\LocaleUrlGenerator;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Seo\IndexationPolicy;
use QuestionAnswer\Modules\Seo\PageIndexation;
use QuestionAnswer\Modules\Seo\RedirectAndStatusResolver;
use QuestionAnswer\Modules\Seo\RobotsDirective;
use QuestionAnswer\Modules\Seo\RobotsTxtGenerator;
use QuestionAnswer\Modules\Web\HreflangLink;

/**
 * Verifies SEO-002 (ADR 0002 D2, D3, D10): self-referencing canonicals and reciprocal
 * hreflang sets, generated robots.txt with sitemap index and AI crawler classes,
 * noindex never appearing on a canonical page, single-hop 301 redirects, and distinct
 * HTTP 404 vs 410 status responses.
 */
final class CanonicalRobotsAndIndexationTest extends TestCase
{
    private const BASE_URL = 'https://qa.example.com';

    /**
     * @var list<string>
     */
    private const LOCALES = ['en', 'de'];

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-seo-002-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
    }

    protected function tearDown(): void
    {
        $compiled = $this->compiledDir . '/layouts/app.php';

        if (is_file($compiled)) {
            unlink($compiled);
        }

        if (is_dir($this->compiledDir . '/layouts')) {
            rmdir($this->compiledDir . '/layouts');
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function policy(): IndexationPolicy
    {
        $urls = new LocaleUrlGenerator(
            routes: [
                'questions.feed' => '/questions',
                'questions.show' => '/questions/{slug}',
            ],
            baseUrl: self::BASE_URL,
            availableLocales: self::LOCALES,
            defaultLocale: 'en',
        );

        return new IndexationPolicy($urls, self::LOCALES, 'en');
    }

    public function testIndexablePageEmitsSelfReferencingCanonicalReciprocalHreflangAndNoNoindex(): void
    {
        $policy = $this->policy();
        $params = [
            'en' => ['slug' => 'how-to-cache'],
            'de' => ['slug' => 'wie-man-cached'],
        ];

        $en = $policy->forPublicPage('en', 'questions.show', self::LOCALES, $params);
        $de = $policy->forPublicPage('de', 'questions.show', self::LOCALES, $params);

        self::assertTrue($en->isCanonicalPage());
        self::assertTrue($en->robots->isIndexable());
        self::assertStringNotContainsString('noindex', $en->robots->toMetaContent());
        self::assertStringNotContainsString('noarchive', $en->robots->toMetaContent());
        self::assertSame('https://qa.example.com/questions/how-to-cache', $en->canonicalUrl);

        self::assertTrue($de->isCanonicalPage());
        self::assertTrue($de->robots->isIndexable());
        self::assertSame('https://qa.example.com/de/questions/wie-man-cached', $de->canonicalUrl);

        $expectedAlternates = [
            ['hreflang' => 'en', 'href' => 'https://qa.example.com/questions/how-to-cache'],
            ['hreflang' => 'de', 'href' => 'https://qa.example.com/de/questions/wie-man-cached'],
            ['hreflang' => 'x-default', 'href' => 'https://qa.example.com/questions/how-to-cache'],
        ];

        self::assertSame($expectedAlternates, $en->hreflangLinks);
        self::assertSame($expectedAlternates, $de->hreflangLinks);
    }

    public function testPaginatedListingsAreSelfCanonicalAndFilteredViewsAreNoindex(): void
    {
        $policy = $this->policy();

        $paginated = $policy->forPublicPage(
            activeLocale: 'en',
            routeName: 'questions.feed',
            publishedLocales: self::LOCALES,
            query: ['cursor' => '2026-12-16_42', 'utm_source' => 'newsletter'],
        );

        self::assertTrue($paginated->isCanonicalPage());
        self::assertTrue($paginated->robots->isIndexable());
        self::assertSame('https://qa.example.com/questions?cursor=2026-12-16_42', $paginated->canonicalUrl);

        $filtered = $policy->forPublicPage(
            activeLocale: 'en',
            routeName: 'questions.feed',
            publishedLocales: self::LOCALES,
            query: ['sort' => 'votes'],
        );

        self::assertFalse($filtered->isCanonicalPage());
        self::assertSame(RobotsDirective::NOINDEX_FOLLOW, $filtered->robots);
        self::assertSame('https://qa.example.com/questions', $filtered->canonicalUrl);
        self::assertSame([], $filtered->hreflangLinks);
    }

    public function testNoindexNeverAppearsOnSelfReferencingCanonicalPage(): void
    {
        $admin = $this->policy()->forNonIndexableSurface('https://qa.example.com/admin');

        self::assertFalse($admin->isCanonicalPage());
        self::assertNull($admin->canonicalUrl);
        self::assertSame(RobotsDirective::NOINDEX_NOFOLLOW, $admin->robots);

        $this->expectException(InvalidArgumentException::class);
        new PageIndexation(
            requestUrl: 'https://qa.example.com/questions/how-to-cache',
            canonicalUrl: 'https://qa.example.com/questions/how-to-cache',
            robots: RobotsDirective::NOINDEX_FOLLOW,
            hreflangLinks: [],
        );
    }

    public function testIndexablePageRejectsMissingSelfCanonicalOrEmptyHreflang(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PageIndexation(
            requestUrl: 'https://qa.example.com/questions/how-to-cache',
            canonicalUrl: 'https://qa.example.com/questions/other',
            robots: RobotsDirective::INDEXABLE,
            hreflangLinks: [
                ['hreflang' => 'en', 'href' => 'https://qa.example.com/questions/how-to-cache'],
            ],
        );
    }

    public function testMarkdownAlternateHeadersAreNoindexAndCanonicalToHtml(): void
    {
        $headers = $this->policy()->markdownAlternateHeaders('https://qa.example.com/questions/how-to-cache');

        self::assertSame('noindex, follow', $headers['X-Robots-Tag']);
        self::assertSame('<https://qa.example.com/questions/how-to-cache>; rel="canonical"', $headers['Link']);
    }

    public function testRobotsTxtReferencesSitemapIndexDisallowsPrivatePathsAndStatesAiPolicy(): void
    {
        $generator = new RobotsTxtGenerator(
            baseUrl: self::BASE_URL,
            allowSearchIndexing: true,
            allowUserFetch: true,
            allowModelTraining: false,
        );

        $response = $generator->toResponse();
        $body = $response->body;

        self::assertSame(200, $response->status);
        self::assertSame('text/plain; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);

        self::assertStringContainsString("User-agent: *\nDisallow: /admin\nDisallow: /api\nDisallow: /auth\nDisallow: /install\nDisallow: /storage\nAllow: /", $body);
        self::assertStringContainsString("User-agent: GPTBot\nUser-agent: ClaudeBot\nUser-agent: CCBot\nDisallow: /", $body);
        self::assertStringContainsString("Sitemap: https://qa.example.com/sitemap.xml\n", $body);
        self::assertStringNotContainsString("\r", $body);
    }

    public function testRobotsTxtRejectsControlCharacterInjectionInPaths(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RobotsTxtGenerator(
            baseUrl: self::BASE_URL,
            extraDisallowPaths: ["/private\r\nAllow: /admin"],
        );
    }

    public function testRedirectsCollapseToSingleHopAndNormalizeCaseAndTrailingSlash(): void
    {
        $resolver = new RedirectAndStatusResolver(
            redirectMap: [
                '/questions/old-slug' => '/questions/mid-slug',
                '/questions/mid-slug' => '/questions/final-slug',
            ],
        );

        // Multi-hop stored chain collapses into a single 301 directly to the final slug.
        $chainRedirect = $resolver->resolveRedirect('/questions/old-slug');
        self::assertNotNull($chainRedirect);
        self::assertSame(301, $chainRedirect->status);
        self::assertSame('/questions/final-slug', $chainRedirect->headers['Location']);

        // Uppercase + trailing slash + stored rename collapses into one 301 hop.
        $combinedRedirect = $resolver->resolveRedirect('/Questions/Old-Slug/');
        self::assertNotNull($combinedRedirect);
        self::assertSame(301, $combinedRedirect->status);
        self::assertSame('/questions/final-slug', $combinedRedirect->headers['Location']);

        // Trailing slash / case normalization alone is a single 301.
        $normRedirect = $resolver->resolveRedirect('/Questions/Fresh/');
        self::assertNotNull($normRedirect);
        self::assertSame(301, $normRedirect->status);
        self::assertSame('/questions/fresh', $normRedirect->headers['Location']);

        // Canonical path requires no redirect.
        self::assertNull($resolver->resolveRedirect('/questions/final-slug'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function unsafeRedirectMapProvider(): iterable
    {
        yield 'direct cycle' => [['/a' => '/b', '/b' => '/a']];
        yield 'self redirect' => [['/a' => '/a']];
        yield 'external URL' => [['/a' => 'https://evil.example/phish']];
        yield 'protocol-relative URL' => [['/a' => '//evil.example/phish']];
        yield 'CRLF header injection' => [['/a' => "/b\r\nSet-Cookie: pwn=1"]];
    }

    /**
     * @param array<string, string> $map
     */
    #[DataProvider('unsafeRedirectMapProvider')]
    public function testUnsafeOrCyclicRedirectMapsFailClosed(array $map): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RedirectAndStatusResolver(redirectMap: $map);
    }

    public function test404And410StayDistinctAndNeverSoft404(): void
    {
        $resolver = new RedirectAndStatusResolver(
            gonePaths: ['/questions/permanently-deleted'],
        );

        $notFound = $resolver->resolveMissingStatus('/questions/never-existed');
        $gone = $resolver->resolveMissingStatus('/questions/permanently-deleted');

        self::assertSame(404, $notFound->status);
        self::assertSame('noindex, nofollow', $notFound->headers['X-Robots-Tag']);
        self::assertSame(410, $gone->status);
        self::assertSame('noindex, nofollow', $gone->headers['X-Robots-Tag']);
        self::assertNotSame($notFound->status, $gone->status);
        self::assertNotSame(200, $notFound->status);
        self::assertNotSame(200, $gone->status);
    }

    public function testAppLayoutRendersRobotsMetaCanonicalAndHreflangCleanly(): void
    {
        $templatePath = dirname(__DIR__, 3) . '/resources/views/layouts/app.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/layouts/app.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $indexable = $this->policy()->forPublicPage(
            activeLocale: 'en',
            routeName: 'questions.show',
            publishedLocales: self::LOCALES,
            parametersByLocale: [
                'en' => ['slug' => 'how-to-cache'],
                'de' => ['slug' => 'wie-man-cached'],
            ],
        );

        $hreflangObjects = array_map(
            static fn (array $item): HreflangLink => new HreflangLink($item['hreflang'], $item['href']),
            $indexable->hreflangLinks
        );

        $indexableHtml = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'How to cache',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => $indexable->canonicalUrl,
            'robotsContent' => $indexable->robots->toMetaContent(),
            'hreflangLinks' => $hreflangObjects,
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [['label' => 'Questions', 'href' => '/questions', 'active' => true]],
            'content' => SafeHtml::fromSanitized('<h1>How to cache</h1>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString(
            '<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1">',
            $indexableHtml
        );
        self::assertStringContainsString(
            '<link rel="canonical" href="https://qa.example.com/questions/how-to-cache">',
            $indexableHtml
        );
        self::assertStringContainsString(
            '<link rel="alternate" hreflang="x-default" href="https://qa.example.com/questions/how-to-cache">',
            $indexableHtml
        );

        $noindex = $this->policy()->forNonIndexableSurface('https://qa.example.com/admin');

        $noindexHtml = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'Admin',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => $noindex->canonicalUrl,
            'robotsContent' => $noindex->robots->toMetaContent(),
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [],
            'content' => SafeHtml::fromSanitized('<h1>Admin</h1>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $noindexHtml);
        self::assertStringNotContainsString('<link rel="canonical"', $noindexHtml);
    }
}
