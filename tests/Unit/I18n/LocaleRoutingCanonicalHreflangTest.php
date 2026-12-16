<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\I18n;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Http\LocaleUrlGenerator;
use QuestionAnswer\Core\Http\Middleware\PublicLocaleMiddleware;
use QuestionAnswer\Core\Localization\CompiledCatalogueLoader;
use QuestionAnswer\Core\Localization\IcuMessageFormatter;
use QuestionAnswer\Core\Localization\IcuTranslator;
use QuestionAnswer\Core\Localization\LocaleNegotiator;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Web\HreflangLink;
use QuestionAnswer\Modules\Web\LocaleHeadBuilder;

/**
 * Verifies I18N-006 (ADR 0001 D4): unprefixed default locale, path-prefixed non-default
 * locales, 404 without redirect on unknown/default-prefixed locales, self-referencing
 * canonicals, reciprocal hreflang sets with x-default, and language switcher rendering.
 */
final class LocaleRoutingCanonicalHreflangTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const AVAILABLE = ['en', 'de', 'ar'];

    private const BASE_URL = 'https://qa.example.com';

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-i18n-006-' . bin2hex(random_bytes(8));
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

    private function urlGenerator(): LocaleUrlGenerator
    {
        return new LocaleUrlGenerator(
            routes: [
                'home' => '/',
                'questions.feed' => '/questions',
                'questions.show' => '/questions/{slug}',
            ],
            baseUrl: self::BASE_URL,
            availableLocales: self::AVAILABLE,
            defaultLocale: 'en',
        );
    }

    private function headBuilder(): LocaleHeadBuilder
    {
        return new LocaleHeadBuilder(
            urls: $this->urlGenerator(),
            availableLocales: self::AVAILABLE,
            defaultLocale: 'en',
            localeLabels: [
                'en' => 'English',
                'de' => 'Deutsch',
                'ar' => 'العربية',
            ],
            localeDirections: [
                'en' => 'ltr',
                'de' => 'ltr',
                'ar' => 'rtl',
            ],
        );
    }

    private function middleware(): PublicLocaleMiddleware
    {
        $catalogues = [
            'en' => ['default' => ['error.not_found' => 'Not found.']],
            'de' => ['default' => ['error.not_found' => 'Nicht gefunden.']],
            'ar' => ['default' => ['error.not_found' => 'غير موجود.']],
        ];

        $negotiator = new LocaleNegotiator();

        return new PublicLocaleMiddleware(
            resolver: $negotiator,
            translator: new IcuTranslator(
                new CompiledCatalogueLoader($catalogues),
                new IcuMessageFormatter(preferIntl: false),
                $negotiator,
                self::AVAILABLE,
                'en',
            ),
            available: self::AVAILABLE,
            defaultLocale: 'en',
        );
    }

    public function testDefaultLocaleIsUnprefixedAndNonDefaultLocalesArePathPrefixed(): void
    {
        $urls = $this->urlGenerator();

        self::assertSame('/', $urls->path('home', ['locale' => 'en']));
        self::assertSame('/de', $urls->path('home', ['locale' => 'de']));
        self::assertSame('/ar', $urls->path('home', ['locale' => 'ar']));

        self::assertSame('/questions/how-to-cache', $urls->path('questions.show', ['locale' => 'en', 'slug' => 'how-to-cache']));
        self::assertSame('/de/questions/wie-man-cached', $urls->path('questions.show', ['locale' => 'de', 'slug' => 'wie-man-cached']));
        self::assertSame('/ar/questions/takhzin', $urls->path('questions.show', ['locale' => 'ar', 'slug' => 'takhzin']));

        self::assertSame(
            'https://qa.example.com/questions/how-to-cache',
            $urls->absolute('questions.show', ['locale' => 'en', 'slug' => 'how-to-cache'])
        );
        self::assertSame(
            'https://qa.example.com/de/questions/wie-man-cached',
            $urls->absolute('questions.show', ['locale' => 'de', 'slug' => 'wie-man-cached'])
        );
    }

    public function testPublicMiddlewareRoutesUnprefixedDefaultAndPrefixedNonDefaultWithoutVaryAcceptLanguage(): void
    {
        $seen = null;
        $middleware = $this->middleware();

        $defaultResponse = $middleware->process(
            new Request(method: 'GET', path: '/questions/how-to-cache'),
            static function (Request $bound) use (&$seen): Response {
                $seen = $bound;

                return new Response(200, 'ok');
            }
        );

        self::assertSame(200, $defaultResponse->status);
        self::assertInstanceOf(Request::class, $seen);
        self::assertSame('en', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_LOCALE));
        self::assertSame('', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_LOCALE_PREFIX));
        self::assertSame('/questions/how-to-cache', $seen->path);
        self::assertSame('en', $defaultResponse->headers['Content-Language']);
        self::assertArrayNotHasKey('Vary', $defaultResponse->headers);
        self::assertArrayNotHasKey('Location', $defaultResponse->headers);

        $seen = null;
        $germanResponse = $middleware->process(
            new Request(method: 'GET', path: '/de/questions/wie-man-cached'),
            static function (Request $bound) use (&$seen): Response {
                $seen = $bound;

                return new Response(200, 'ok');
            }
        );

        self::assertSame(200, $germanResponse->status);
        self::assertInstanceOf(Request::class, $seen);
        self::assertSame('de', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_LOCALE));
        self::assertSame('/de', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_LOCALE_PREFIX));
        self::assertSame('/questions/wie-man-cached', $seen->path);
        self::assertSame('de', $germanResponse->headers['Content-Language']);
        self::assertArrayNotHasKey('Vary', $germanResponse->headers);
    }

    public function testAcceptLanguageNeverRedirectsOrMutatesUnprefixedLocaleAndOnlySuggests(): void
    {
        $seen = null;

        $response = $this->middleware()->process(
            new Request(
                method: 'GET',
                path: '/questions',
                headers: ['accept-language' => 'de,en;q=0.8'],
            ),
            static function (Request $bound) use (&$seen): Response {
                $seen = $bound;

                return new Response(200, 'ok');
            }
        );

        self::assertSame(200, $response->status);
        self::assertArrayNotHasKey('Location', $response->headers);
        self::assertArrayNotHasKey('Vary', $response->headers);
        self::assertInstanceOf(Request::class, $seen);
        self::assertSame('en', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_LOCALE));
        self::assertSame('de', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_SUGGESTED_LOCALE));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedLocalePrefixProvider(): iterable
    {
        yield 'unknown two-letter prefix' => ['/fr/questions'];
        yield 'unknown root prefix' => ['/es'];
        yield 'unknown regional prefix' => ['/pt-BR/questions/42'];
        yield 'uninstalled regional variant of installed language' => ['/de-AT/questions'];
        yield 'prefixed default locale root' => ['/en'];
        yield 'prefixed default locale path' => ['/en/questions/how-to-cache'];
    }

    #[DataProvider('rejectedLocalePrefixProvider')]
    public function testUnknownOrDefaultPrefixedLocalesReturn404WithoutRedirect(string $path): void
    {
        $called = false;

        $response = $this->middleware()->process(
            new Request(method: 'GET', path: $path),
            static function (Request $bound) use (&$called): Response {
                $called = true;

                return new Response(200, 'must not run');
            }
        );

        self::assertSame(404, $response->status);
        self::assertFalse($called, 'Downstream handler must not run for an unknown or default-prefixed locale.');
        self::assertArrayNotHasKey('Location', $response->headers, 'Must return 404 without redirecting.');
        self::assertArrayNotHasKey('Vary', $response->headers);
    }

    public function testNonLocalePathsPassThroughUnprefixedInDefaultLocale(): void
    {
        foreach (['/api/v1/questions', '/admin/dashboard', '/topics/php', '/faq'] as $path) {
            $seen = null;

            $response = $this->middleware()->process(
                new Request(method: 'GET', path: $path),
                static function (Request $bound) use (&$seen): Response {
                    $seen = $bound;

                    return new Response(200, 'ok');
                }
            );

            self::assertSame(200, $response->status);
            self::assertInstanceOf(Request::class, $seen);
            self::assertSame('en', $seen->attribute(PublicLocaleMiddleware::ATTRIBUTE_LOCALE));
            self::assertSame($path, $seen->path);
        }
    }

    public function testEveryLocalePageEmitsSelfReferencingCanonicalAndReciprocalHreflangWithXDefault(): void
    {
        $builder = $this->headBuilder();
        $published = ['en', 'de', 'ar'];
        $paramsByLocale = [
            'en' => ['slug' => 'how-to-cache'],
            'de' => ['slug' => 'wie-man-cached'],
            'ar' => ['slug' => 'kayfa-takhzin'],
        ];

        $metadataByLocale = [];

        foreach ($published as $locale) {
            $metadataByLocale[$locale] = $builder->forPage(
                activeLocale: $locale,
                routeName: 'questions.show',
                publishedLocales: $published,
                parametersByLocale: $paramsByLocale,
            );
        }

        self::assertSame('https://qa.example.com/questions/how-to-cache', $metadataByLocale['en']->canonicalUrl);
        self::assertSame('https://qa.example.com/de/questions/wie-man-cached', $metadataByLocale['de']->canonicalUrl);
        self::assertSame('https://qa.example.com/ar/questions/kayfa-takhzin', $metadataByLocale['ar']->canonicalUrl);

        foreach ($published as $sourceLocale) {
            $meta = $metadataByLocale[$sourceLocale];
            $map = [];

            foreach ($meta->hreflangLinks as $link) {
                $map[$link->hreflang] = $link->href;
            }

            // Every published locale + x-default must be present.
            self::assertCount(4, $map);
            self::assertSame($meta->canonicalUrl, $map[$sourceLocale], 'Hreflang set must include self-referencing canonical.');
            self::assertSame($metadataByLocale['en']->canonicalUrl, $map['x-default'], 'x-default must point to the default locale.');

            // Reciprocity: every target locale B referenced by A must link back to A's canonical URL.
            foreach ($published as $targetLocale) {
                self::assertSame($metadataByLocale[$targetLocale]->canonicalUrl, $map[$targetLocale]);

                $targetLinks = [];

                foreach ($metadataByLocale[$targetLocale]->hreflangLinks as $targetLink) {
                    $targetLinks[$targetLink->hreflang] = $targetLink->href;
                }

                self::assertSame(
                    $meta->canonicalUrl,
                    $targetLinks[$sourceLocale] ?? null,
                    sprintf('Hreflang link from %s to %s must be reciprocal.', $sourceLocale, $targetLocale)
                );
            }
        }
    }

    public function testUnpublishedLocaleIsExcludedFromHreflangFallsBackInSwitcherAndRejectsDirectBuild(): void
    {
        $builder = $this->headBuilder();
        $published = ['en', 'de'];
        $paramsByLocale = [
            'en' => ['slug' => 'how-to-cache'],
            'de' => ['slug' => 'wie-man-cached'],
        ];

        $meta = $builder->forPage(
            activeLocale: 'de',
            routeName: 'questions.show',
            publishedLocales: $published,
            parametersByLocale: $paramsByLocale,
            query: ['sort' => 'votes'],
            fallbackRouteName: 'questions.feed',
        );

        $hreflangs = array_map(static fn (HreflangLink $l): string => $l->hreflang, $meta->hreflangLinks);
        self::assertSame(['en', 'de', 'x-default'], $hreflangs);

        self::assertCount(3, $meta->switcherOptions);
        self::assertSame('/questions/how-to-cache?sort=votes', $meta->switcherOptions[0]->href);
        self::assertTrue($meta->switcherOptions[0]->translated);
        self::assertFalse($meta->switcherOptions[0]->active);

        self::assertSame('/de/questions/wie-man-cached?sort=votes', $meta->switcherOptions[1]->href);
        self::assertTrue($meta->switcherOptions[1]->translated);
        self::assertTrue($meta->switcherOptions[1]->active);

        self::assertSame('/ar/questions?sort=votes', $meta->switcherOptions[2]->href);
        self::assertFalse($meta->switcherOptions[2]->translated);
        self::assertFalse($meta->switcherOptions[2]->active);

        $this->expectException(InvalidArgumentException::class);
        $builder->forPage(
            activeLocale: 'ar',
            routeName: 'questions.show',
            publishedLocales: $published,
            parametersByLocale: $paramsByLocale,
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string|int>, array<string, string|int>}>
     */
    public static function invalidUrlInputProvider(): iterable
    {
        yield 'unknown locale' => ['questions.feed', ['locale' => 'fr'], []];
        yield 'control chars in locale' => ['questions.feed', ['locale' => "de\r\nSet-Cookie: x=1"], []];
        yield 'control chars in route param' => ['questions.show', ['locale' => 'en', 'slug' => "bad\nvalue"], []];
        yield 'control chars in query value' => ['questions.feed', ['locale' => 'en'], ['q' => "x\0y"]];
        yield 'unknown route' => ['does.not.exist', ['locale' => 'en'], []];
        yield 'missing required param' => ['questions.show', ['locale' => 'en'], []];
    }

    /**
     * @param array<string, string|int> $parameters
     * @param array<string, string|int> $query
     */
    #[DataProvider('invalidUrlInputProvider')]
    public function testUrlGeneratorRejectsInvalidLocalesParamsAndRoutes(
        string $route,
        array $parameters,
        array $query,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->urlGenerator()->path($route, $parameters, $query);
    }

    public function testAppLayoutCompilesAndRendersCanonicalHreflangAndLanguageSwitcher(): void
    {
        $templatePath = dirname(__DIR__, 3) . '/resources/views/layouts/app.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/layouts/app.php', $compiler->compile($source));

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $meta = $this->headBuilder()->forPage(
            activeLocale: 'ar',
            routeName: 'questions.show',
            publishedLocales: ['en', 'de', 'ar'],
            parametersByLocale: [
                'en' => ['slug' => 'how-to-cache'],
                'de' => ['slug' => 'wie-man-cached'],
                'ar' => ['slug' => 'kayfa-takhzin'],
            ],
        );

        $html = $engine->render('layouts/app', [
            'locale' => $meta->locale,
            'dir' => $meta->direction,
            'theme' => 'system',
            'title' => 'سؤال حول التخزين المؤقت',
            'siteName' => 'QuestionAnswer',
            'homeUrl' => '/ar',
            'canonicalUrl' => $meta->canonicalUrl,
            'hreflangLinks' => $meta->hreflangLinks,
            'languageSwitcher' => $meta->switcherOptions,
            'languageSwitcherLabel' => 'اختيار اللغة',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'تخطي إلى المحتوى',
            'primaryNavLabel' => 'التنقل الرئيسي',
            'mobileNavLabel' => 'التنقل للجوال',
            'navItems' => [
                ['label' => 'الأسئلة', 'href' => '/ar/questions', 'active' => true],
            ],
            'content' => SafeHtml::fromSanitized('<article><h1>سؤال</h1></article>'),
            'footerText' => 'QuestionAnswer CMS',
        ]);

        self::assertStringContainsString('<html lang="ar" dir="rtl" data-theme="system">', $html);
        self::assertStringContainsString('<link rel="canonical" href="https://qa.example.com/ar/questions/kayfa-takhzin">', $html);
        self::assertStringContainsString('<link rel="alternate" hreflang="en" href="https://qa.example.com/questions/how-to-cache">', $html);
        self::assertStringContainsString('<link rel="alternate" hreflang="de" href="https://qa.example.com/de/questions/wie-man-cached">', $html);
        self::assertStringContainsString('<link rel="alternate" hreflang="ar" href="https://qa.example.com/ar/questions/kayfa-takhzin">', $html);
        self::assertStringContainsString('<link rel="alternate" hreflang="x-default" href="https://qa.example.com/questions/how-to-cache">', $html);
        self::assertStringContainsString('<a class="qa-brand" href="/ar">QuestionAnswer</a>', $html);
        self::assertStringContainsString('<nav class="qa-lang-switcher" aria-label="اختيار اللغة">', $html);
        self::assertStringContainsString('href="/ar/questions/kayfa-takhzin" hreflang="ar" lang="ar" aria-current="true"', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<style>', $html);
    }
}
