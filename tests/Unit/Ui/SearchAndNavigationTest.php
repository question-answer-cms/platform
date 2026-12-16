<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies UI-004: server-rendered search page and site navigation (topics, recent, unanswered)
 * working without JavaScript, preserving query and locale in links, announcing result counts
 * to screen readers, and providing accessible names without XSS or inline script regressions.
 */
final class SearchAndNavigationTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-search-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
        mkdir($this->compiledDir . '/navigation', 0700, true);
        mkdir($this->compiledDir . '/search', 0700, true);
    }

    protected function tearDown(): void
    {
        $files = [
            $this->compiledDir . '/layouts/app.php',
            $this->compiledDir . '/navigation/browse.php',
            $this->compiledDir . '/search/index.php',
        ];

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $dirs = [
            $this->compiledDir . '/layouts',
            $this->compiledDir . '/navigation',
            $this->compiledDir . '/search',
            $this->compiledDir,
        ];

        foreach ($dirs as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function compileTemplate(string $relative): void
    {
        $source = file_get_contents($this->root() . '/resources/views/' . $relative);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/' . $relative, $compiler->compile($source));
    }

    public function testSearchPageWorksWithoutJavaScriptAndAnnouncesResultCounts(): void
    {
        $this->compileTemplate('layouts/app.php');
        $this->compileTemplate('search/index.php');

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $searchBody = $engine->render('search/index', [
            'heading' => 'Search',
            'searchFormLabel' => 'Site search',
            'searchInputLabel' => 'Search questions and answers',
            'searchSubmitLabel' => 'Search',
            'searchActionUrl' => '/de/search',
            'query' => 'opcache preload',
            'locale' => 'de',
            'includeLocaleField' => true,
            'resultCountAnnouncement' => '2 results for "opcache preload".',
            'fallbackDisclosure' => 'Showing fallback results from "en".',
            'emptyMessage' => 'No matching questions found.',
            'filtersLabel' => 'Search filters',
            'filterLinks' => [
                ['label' => 'All', 'href' => '/de/search?q=opcache+preload', 'active' => true],
                ['label' => 'Topics', 'href' => '/de/topics?q=opcache+preload', 'active' => false],
                ['label' => 'Recent', 'href' => '/de/recent?q=opcache+preload', 'active' => false],
                ['label' => 'Unanswered', 'href' => '/de/unanswered?q=opcache+preload', 'active' => false],
            ],
            'results' => [
                [
                    'id' => '101',
                    'title' => 'OPcache preload on shared hosting',
                    'url' => '/de/questions/101-opcache-preload',
                    'snippet' => 'How compiled artifacts work without opcache_reset().',
                    'locale' => 'en',
                    'answerCount' => 3,
                    'score' => 12,
                    'createdAt' => '2026-12-10',
                ],
                [
                    'id' => '102',
                    'title' => 'Compiled container benchmarks',
                    'url' => '/de/questions/102-compiled-container',
                    'snippet' => 'Zero reflection on the request path.',
                    'locale' => 'de',
                    'answerCount' => 1,
                    'score' => 5,
                    'createdAt' => '2026-12-11',
                ],
            ],
            'paginationLabel' => 'Search results pages',
            'nextPageLabel' => 'Next page',
            'endOfListLabel' => 'End of results',
            'nextPageUrl' => '/de/search?q=opcache+preload&cursor=eyJyZWxldmFuY2UiOjMsImlkIjoiMTAyIn0',
        ]);

        $page = $engine->render('layouts/app', [
            'locale' => 'de',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'Search — QuestionAnswer',
            'siteName' => 'QuestionAnswer',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to main content',
            'primaryNavLabel' => 'Primary',
            'mobileNavLabel' => 'Mobile',
            'navItems' => [
                ['label' => 'Topics', 'href' => '/de/topics?q=opcache+preload', 'active' => false],
                ['label' => 'Recent', 'href' => '/de/recent?q=opcache+preload', 'active' => false],
                ['label' => 'Unanswered', 'href' => '/de/unanswered?q=opcache+preload', 'active' => false],
            ],
            'content' => SafeHtml::fromSanitized($searchBody),
            'footerText' => 'QuestionAnswer',
        ]);

        // Zero JavaScript required: plain GET form with bound label + search input + submit button.
        self::assertStringNotContainsString('<script', $page);
        self::assertStringContainsString('role="search" aria-label="Site search" method="get" action="/de/search"', $page);
        self::assertStringContainsString('<label class="qa-search-label" for="qa-search-input">Search questions and answers</label>', $page);
        self::assertStringContainsString('<input id="qa-search-input" class="qa-search-input" type="search" name="q" value="opcache preload"', $page);
        self::assertStringContainsString('<input type="hidden" name="locale" value="de">', $page);
        self::assertStringContainsString('<button class="qa-button qa-button-primary" type="submit">Search</button>', $page);

        // Screen-reader result count announcement and fallback disclosure live regions.
        self::assertStringContainsString(
            '<p class="qa-search-status" role="status" aria-live="polite" aria-atomic="true">2 results for &quot;opcache preload&quot;.</p>',
            $page
        );
        self::assertStringContainsString(
            '<p class="qa-search-disclosure" role="status" aria-live="polite">Showing fallback results from &quot;en&quot;.</p>',
            $page
        );

        // Query and locale preserved in filter links, nav links, and pagination links.
        self::assertStringContainsString('href="/de/topics?q=opcache+preload"', $page);
        self::assertStringContainsString('href="/de/recent?q=opcache+preload"', $page);
        self::assertStringContainsString('href="/de/unanswered?q=opcache+preload"', $page);
        self::assertStringContainsString(
            'rel="next" href="/de/search?q=opcache+preload&amp;cursor=eyJyZWxldmFuY2UiOjMsImlkIjoiMTAyIn0"',
            $page
        );

        // Language of parts and bidi isolation on result cards.
        self::assertStringContainsString('<article class="qa-card" lang="en">', $page);
        self::assertStringContainsString('<h2 class="qa-card-title" dir="auto">', $page);
    }

    public function testSiteNavigationRendersTopicsRecentUnansweredWithAccessibleNamesAndLocale(): void
    {
        $this->compileTemplate('navigation/browse.php');

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $nav = $engine->render('navigation/browse', [
            'navLabel' => 'Browse questions',
            'links' => [
                ['id' => 'topics', 'label' => 'Topics', 'href' => '/ar/topics?q=php', 'active' => false],
                ['id' => 'recent', 'label' => 'Recent', 'href' => '/ar/recent?q=php', 'active' => true],
                ['id' => 'unanswered', 'label' => 'Unanswered', 'href' => '/ar/unanswered?q=php', 'active' => false],
            ],
        ]);

        self::assertStringContainsString('<nav class="qa-browse-nav" aria-label="Browse questions">', $nav);
        self::assertStringContainsString('href="/ar/topics?q=php">Topics</a>', $nav);
        self::assertStringContainsString('href="/ar/recent?q=php" aria-current="page">Recent</a>', $nav);
        self::assertStringContainsString('href="/ar/unanswered?q=php">Unanswered</a>', $nav);
        self::assertStringNotContainsString('<script', $nav);
    }

    public function testSearchPageRendersAccessibleEmptyStateForZeroResults(): void
    {
        $this->compileTemplate('search/index.php');

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $html = $engine->render('search/index', [
            'heading' => 'Search',
            'searchFormLabel' => 'Site search',
            'searchInputLabel' => 'Search',
            'searchSubmitLabel' => 'Search',
            'searchActionUrl' => '/search',
            'query' => 'nonexistent',
            'locale' => 'en',
            'includeLocaleField' => false,
            'resultCountAnnouncement' => '0 results for "nonexistent".',
            'fallbackDisclosure' => null,
            'emptyMessage' => 'No matching questions found.',
            'filtersLabel' => 'Search filters',
            'filterLinks' => [],
            'results' => [],
            'paginationLabel' => 'Search results pages',
            'nextPageLabel' => 'Next page',
            'endOfListLabel' => 'End of results',
            'nextPageUrl' => null,
        ]);

        self::assertStringContainsString('role="status" aria-live="polite" aria-atomic="true">0 results for &quot;nonexistent&quot;.</p>', $html);
        self::assertStringContainsString('<p class="qa-empty-state">No matching questions found.</p>', $html);
        self::assertStringNotContainsString('<ol class="qa-search-results">', $html);
    }

    public function testEscapesUntrustedQueryTitlesAndRejectsUnsafeUrlsFailClosed(): void
    {
        $this->compileTemplate('search/index.php');
        $this->compileTemplate('navigation/browse.php');

        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $searchHtml = $engine->render('search/index', [
            'heading' => 'Search',
            'searchFormLabel' => 'Site search',
            'searchInputLabel' => 'Search',
            'searchSubmitLabel' => 'Search',
            'searchActionUrl' => 'javascript:alert(1)',
            'query' => '"><script>alert(1)</script>',
            'locale' => 'en',
            'includeLocaleField' => false,
            'resultCountAnnouncement' => '1 result',
            'fallbackDisclosure' => null,
            'emptyMessage' => 'Empty',
            'filtersLabel' => 'Filters',
            'filterLinks' => [],
            'results' => [
                [
                    'id' => '1',
                    'title' => '<img src=x onerror=alert(1)>',
                    'url' => 'javascript:alert(2)',
                    'snippet' => '<script>evil()</script>',
                    'locale' => 'en',
                    'answerCount' => 0,
                    'score' => 0,
                    'createdAt' => '2026-12-16',
                ],
            ],
            'paginationLabel' => 'Pages',
            'nextPageLabel' => 'Next',
            'endOfListLabel' => 'End',
            'nextPageUrl' => 'javascript:alert(3)',
        ]);

        self::assertStringNotContainsString('<script>alert(1)</script>', $searchHtml);
        self::assertStringNotContainsString('<script>evil()</script>', $searchHtml);
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $searchHtml);
        self::assertStringNotContainsString('javascript:', $searchHtml);

        $navHtml = $engine->render('navigation/browse', [
            'navLabel' => 'Browse',
            'links' => [
                ['id' => 'topics', 'label' => '<b>Topics</b>', 'href' => 'javascript:alert(4)', 'active' => false],
            ],
        ]);

        self::assertStringNotContainsString('<b>Topics</b>', $navHtml);
        self::assertStringNotContainsString('javascript:', $navHtml);
    }
}
