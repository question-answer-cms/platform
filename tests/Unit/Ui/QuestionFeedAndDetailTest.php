<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\ReadProjection;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Cache\InMemoryCacheStore;
use QuestionAnswer\Core\Content\ProjectionCache;
use QuestionAnswer\Core\Content\ProjectionRenderer;
use QuestionAnswer\Core\Content\Representation;
use QuestionAnswer\Core\Database\InMemoryQueryProfiler;
use QuestionAnswer\Core\Database\QueryAssertions;
use QuestionAnswer\Core\Database\QueryBudget;
use QuestionAnswer\Core\Database\QueryBudgetViolation;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;

/**
 * Verifies UI-002 question feed and detail SSR rendering from ReadProjection,
 * canonical links, keyset pagination without JavaScript, and declared query budgets.
 */
final class QuestionFeedAndDetailTest extends TestCase
{
    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-questions-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
        mkdir($this->compiledDir . '/questions', 0700, true);

        $root = dirname(__DIR__, 3);
        $compiler = new TemplateCompiler();

        foreach (['/layouts/app.php', '/questions/feed.php', '/questions/detail.php'] as $rel) {
            $source = file_get_contents($root . '/resources/views' . $rel);
            self::assertIsString($source);
            file_put_contents($this->compiledDir . $rel, $compiler->compile($source));
        }
    }

    protected function tearDown(): void
    {
        foreach (['/layouts/app.php', '/questions/feed.php', '/questions/detail.php'] as $rel) {
            if (is_file($this->compiledDir . $rel)) {
                unlink($this->compiledDir . $rel);
            }
        }

        foreach (['/layouts', '/questions', ''] as $rel) {
            if (is_dir($this->compiledDir . $rel)) {
                rmdir($this->compiledDir . $rel);
            }
        }
    }

    private function projection(string $id, string $slug, string $title): ReadProjection
    {
        return new ReadProjection(
            document: new DocumentModel(
                resourceType: 'question',
                resourceId: $id,
                locale: 'en',
                slug: $slug,
                title: $title,
                blocks: [
                    new ContentBlock('paragraph', [
                        'text' => 'Install PHP 8.5 with pdo_mysql, sodium, openssl, and mbstring.',
                    ]),
                ],
                visibility: Visibility::PUBLIC,
                revisionHash: 'rev-' . $id,
                updatedAt: '2026-12-15T10:00:00Z',
                authorName: 'Ada Lovelace',
                sources: ['https://www.php.net/releases/8.5/en.php'],
            ),
            publishedLocales: ['en'],
            metadata: ['topics' => ['php', 'shared-hosting']],
        );
    }

    public function testQuestionFeedRendersFromProjectionsWithCanonicalAndKeysetPagination(): void
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $first = $this->projection('101', 'php-85-extensions', 'Which PHP 8.5 extensions are required?');
        $second = $this->projection('102', 'xss-title', 'Safe <script>alert(1)</script> title');

        $feedHtml = $engine->render('questions/feed', [
            'heading' => 'Recent questions',
            'emptyMessage' => 'No questions yet.',
            'paginationLabel' => 'Question pagination',
            'nextPageLabel' => 'Next page',
            'endOfListLabel' => 'You have reached the end.',
            'items' => [
                [
                    'projection' => $first,
                    'url' => '/questions/php-85-extensions',
                    'excerpt' => 'Install PHP 8.5 with pdo_mysql, sodium, openssl, and mbstring.',
                    'answerCount' => 3,
                    'score' => 14,
                ],
                [
                    'projection' => $second,
                    'url' => '/questions/xss-title',
                    'excerpt' => 'Escaped excerpt.',
                    'answerCount' => 0,
                    'score' => 1,
                ],
            ],
            'nextPageUrl' => '/questions?cursor=eyJpZCI6IjEwMiJ9',
        ]);

        $pageHtml = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => 'Recent questions — QuestionAnswer',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://example.com/questions',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [
                ['label' => 'Questions', 'href' => '/questions', 'active' => true],
            ],
            'content' => SafeHtml::fromSanitized($feedHtml),
            'footerText' => 'QuestionAnswer',
        ]);

        self::assertStringContainsString('<link rel="canonical" href="https://example.com/questions">', $pageHtml);
        self::assertStringContainsString('Which PHP 8.5 extensions are required?', $pageHtml);
        self::assertStringContainsString('href="/questions/php-85-extensions"', $pageHtml);
        self::assertStringContainsString('rel="next" href="/questions?cursor=eyJpZCI6IjEwMiJ9"', $pageHtml);
        self::assertStringNotContainsString('offset=', $pageHtml);
        self::assertStringNotContainsString('<script>', $pageHtml);
        self::assertStringNotContainsString('<style>', $pageHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $pageHtml);
    }

    public function testQuestionFeedShowsEndOfListWhenNoNextCursorExists(): void
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('questions/feed', [
            'heading' => 'Recent questions',
            'emptyMessage' => 'No questions yet.',
            'paginationLabel' => 'Question pagination',
            'nextPageLabel' => 'Next page',
            'endOfListLabel' => 'End of questions.',
            'items' => [
                [
                    'projection' => $this->projection('101', 'php-85', 'PHP 8.5'),
                    'url' => '/questions/php-85',
                    'excerpt' => 'Excerpt',
                    'answerCount' => 1,
                    'score' => 2,
                ],
            ],
            'nextPageUrl' => null,
        ]);

        self::assertStringNotContainsString('rel="next"', $html);
        self::assertStringContainsString('End of questions.', $html);
    }

    public function testQuestionDetailRendersFromProjectionRendererWithinQueryBudget(): void
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $renderer = new ProjectionRenderer();
        $cache = new ProjectionCache(new InMemoryCacheStore());
        $projection = $this->projection('101', 'php-85-extensions', 'Which PHP 8.5 extensions are required?');

        $budget = new QueryBudget([
            'questions.detail' => 8,
            'questions.detail.cached' => 0,
        ]);
        $assertions = new QueryAssertions($budget);

        // Uncached pass: simulate bounded 3-query projection load, render from projection, cache it.
        $uncachedProfiler = new InMemoryQueryProfiler();
        $loaded = $cache->remember(
            'question',
            '101',
            'en',
            Visibility::PUBLIC,
            'rev-101',
            static function () use ($uncachedProfiler, $projection): ReadProjection {
                $uncachedProfiler->record('SELECT id, title, body_text FROM content_nodes WHERE slug = ?', 1.1);
                $uncachedProfiler->record('SELECT id, body_text FROM content_nodes WHERE root_id = ?', 1.4);
                $uncachedProfiler->record('SELECT slug FROM topics WHERE id IN (?)', 0.6);

                return $projection;
            }
        );

        $projectedHtml = $renderer->render($loaded, Representation::Html);

        $detailHtml = $engine->render('questions/detail', [
            'projection' => $projection,
            'projectedHtml' => SafeHtml::fromSanitized($projectedHtml),
            'feedUrl' => '/questions',
            'feedLabel' => 'All questions',
            'answerCount' => 3,
            'score' => 14,
            'topics' => ['php', 'shared-hosting'],
        ]);

        $pageHtml = $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => $projection->document->title . ' — QuestionAnswer',
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => 'https://example.com/questions/php-85-extensions',
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => [
                ['label' => 'Questions', 'href' => '/questions', 'active' => true],
            ],
            'content' => SafeHtml::fromSanitized($detailHtml),
            'footerText' => 'QuestionAnswer',
        ]);

        self::assertSame(3, $assertions->withinBudget($uncachedProfiler, 'questions.detail'));
        $assertions->noNPlusOne($uncachedProfiler);

        self::assertStringContainsString(
            '<link rel="canonical" href="https://example.com/questions/php-85-extensions">',
            $pageHtml
        );
        self::assertStringContainsString('<h1>Which PHP 8.5 extensions are required?</h1>', $pageHtml);
        self::assertStringContainsString('https://www.php.net/releases/8.5/en.php', $pageHtml);
        self::assertStringContainsString('rel="nofollow noopener"', $pageHtml);
        self::assertStringContainsString('shared-hosting', $pageHtml);
        self::assertStringNotContainsString('<script>', $pageHtml);

        // Warm cache pass: zero queries issued when served from ProjectionCache.
        $warmProfiler = new InMemoryQueryProfiler();
        $cached = $cache->remember(
            'question',
            '101',
            'en',
            Visibility::PUBLIC,
            'rev-101',
            static function () use ($warmProfiler, $projection): ReadProjection {
                $warmProfiler->record('SELECT should_never_run FROM content_nodes', 1.0);

                return $projection;
            }
        );
        self::assertSame($projection->document->resourceId, $cached->document->resourceId);
        $assertions->noQueries($warmProfiler, 'questions.detail.cached');
    }

    public function testOverBudgetQuestionPageFailsQueryBudgetAssertion(): void
    {
        $budget = new QueryBudget(['questions.detail' => 8]);
        $assertions = new QueryAssertions($budget);
        $profiler = new InMemoryQueryProfiler();

        for ($i = 1; $i <= 9; $i++) {
            $profiler->record('SELECT * FROM table_' . $i . ' WHERE id = ?', 0.5);
        }

        $this->expectException(QueryBudgetViolation::class);

        $assertions->withinBudget($profiler, 'questions.detail');
    }
}
