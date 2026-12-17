<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Content\ReadProjection;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Rendering\SafeHtml;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\DashboardMetrics;

/**
 * Enforces UI-008 asset budgets and visual regression baselines in CI:
 * - Initial JavaScript <= 30 KB compressed (30,720 bytes)
 * - Initial CSS <= 20 KB compressed (20,480 bytes)
 * - Default text page (HTML + initial CSS + initial JS) <= 100 KB compressed (102,400 bytes)
 * - Visual snapshots of the feed, question page, and admin shell match approved baselines.
 */
final class AssetBudgetsAndVisualRegressionTest extends TestCase
{
    private const MAX_JS_COMPRESSED_BYTES = 30720;
    private const MAX_CSS_COMPRESSED_BYTES = 20480;
    private const MAX_PAGE_COMPRESSED_BYTES = 102400;

    private string $compiledDir = '';

    protected function setUp(): void
    {
        $this->compiledDir = sys_get_temp_dir() . '/qa-ui-008-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/layouts', 0700, true);
        mkdir($this->compiledDir . '/questions', 0700, true);
        mkdir($this->compiledDir . '/admin', 0700, true);

        $compiler = new TemplateCompiler();

        foreach (['/layouts/app.php', '/questions/feed.php', '/questions/detail.php', '/admin/dashboard.php'] as $rel) {
            $source = file_get_contents($this->root() . '/resources/views' . $rel);
            self::assertIsString($source);
            file_put_contents($this->compiledDir . $rel, $compiler->compile($source));
        }
    }

    protected function tearDown(): void
    {
        foreach (['/layouts/app.php', '/questions/feed.php', '/questions/detail.php', '/admin/dashboard.php'] as $rel) {
            if (is_file($this->compiledDir . $rel)) {
                unlink($this->compiledDir . $rel);
            }
        }

        foreach (['/layouts', '/questions', '/admin', ''] as $rel) {
            if (is_dir($this->compiledDir . $rel)) {
                rmdir($this->compiledDir . $rel);
            }
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @param list<string> $paths
     */
    private function compressedBytesOfFiles(array $paths): int
    {
        $total = 0;

        foreach ($paths as $path) {
            $content = file_get_contents($path);
            self::assertIsString($content, sprintf('Expected readable asset at %s', $path));
            $encoded = gzencode($content, 9);
            self::assertIsString($encoded);
            $total += strlen($encoded);
        }

        return $total;
    }

    private function compressedBytesOfString(string $payload): int
    {
        $encoded = gzencode($payload, 9);
        self::assertIsString($encoded);

        return strlen($encoded);
    }

    /**
     * @return list<string>
     */
    private function publicAssetsByExtension(string $extension, bool $excludeServiceWorker = false): array
    {
        $matches = glob($this->root() . '/public/assets/*.' . $extension);
        self::assertIsArray($matches);
        sort($matches, SORT_STRING);

        if (!$excludeServiceWorker) {
            return $matches;
        }

        return array_values(array_filter(
            $matches,
            static fn (string $path): bool => basename($path) !== 'sw.js',
        ));
    }

    private function assertWithinBudget(int $actualBytes, int $maxBytes, string $label): void
    {
        self::assertLessThanOrEqual(
            $maxBytes,
            $actualBytes,
            sprintf('%s compressed size (%d bytes) exceeds budget of %d bytes.', $label, $actualBytes, $maxBytes),
        );
    }

    public function testInitialJavaScriptStaysWithinThirtyKilobyteCompressedBudget(): void
    {
        $initialJsFiles = $this->publicAssetsByExtension('js', excludeServiceWorker: true);
        self::assertNotEmpty($initialJsFiles, 'Expected at least one initial JavaScript asset in public/assets/.');

        $bytes = $this->compressedBytesOfFiles($initialJsFiles);
        $this->assertWithinBudget($bytes, self::MAX_JS_COMPRESSED_BYTES, 'Initial JavaScript');
    }

    public function testInitialCssStaysWithinTwentyKilobyteCompressedBudget(): void
    {
        $cssFiles = $this->publicAssetsByExtension('css');
        self::assertNotEmpty($cssFiles, 'Expected at least one CSS asset in public/assets/.');

        $bytes = $this->compressedBytesOfFiles($cssFiles);
        $this->assertWithinBudget($bytes, self::MAX_CSS_COMPRESSED_BYTES, 'Initial CSS');
    }

    public function testDefaultTextPagesStayWithinHundredKilobyteCompressedBudget(): void
    {
        $cssBytes = $this->compressedBytesOfFiles($this->publicAssetsByExtension('css'));
        $jsBytes = $this->compressedBytesOfFiles($this->publicAssetsByExtension('js', excludeServiceWorker: true));

        $feedPageBytes = $this->compressedBytesOfString($this->renderFeedHtml()) + $cssBytes + $jsBytes;
        $detailPageBytes = $this->compressedBytesOfString($this->renderQuestionPageHtml()) + $cssBytes + $jsBytes;

        $this->assertWithinBudget($feedPageBytes, self::MAX_PAGE_COMPRESSED_BYTES, 'Default feed page');
        $this->assertWithinBudget($detailPageBytes, self::MAX_PAGE_COMPRESSED_BYTES, 'Default question page');
    }

    public function testBudgetChecksDetectOversizedPayloads(): void
    {
        $oversizedJs = random_bytes(self::MAX_JS_COMPRESSED_BYTES + 2048);
        $oversizedCss = random_bytes(self::MAX_CSS_COMPRESSED_BYTES + 2048);
        $oversizedPage = random_bytes(self::MAX_PAGE_COMPRESSED_BYTES + 4096);

        self::assertGreaterThan(self::MAX_JS_COMPRESSED_BYTES, $this->compressedBytesOfString($oversizedJs));
        self::assertGreaterThan(self::MAX_CSS_COMPRESSED_BYTES, $this->compressedBytesOfString($oversizedCss));
        self::assertGreaterThan(self::MAX_PAGE_COMPRESSED_BYTES, $this->compressedBytesOfString($oversizedPage));
    }

    public function testFeedVisualSnapshotMatchesApprovedBaseline(): void
    {
        $this->assertMatchesVisualBaseline('feed.html', $this->renderFeedHtml());
    }

    public function testQuestionPageVisualSnapshotMatchesApprovedBaseline(): void
    {
        $this->assertMatchesVisualBaseline('question-page.html', $this->renderQuestionPageHtml());
    }

    public function testAdminShellVisualSnapshotMatchesApprovedBaseline(): void
    {
        $this->assertMatchesVisualBaseline('admin-shell.html', $this->renderAdminShellHtml());
    }

    public function testUnapprovedVisualDriftIsDetectedAgainstBaseline(): void
    {
        $baselinePath = $this->root() . '/tests/Fixtures/visual-baselines/admin-shell.html';
        $baseline = file_get_contents($baselinePath);
        self::assertIsString($baseline);

        $drifted = str_replace('Admin Dashboard', 'Admin Dashboard (unapproved drift)', $this->renderAdminShellHtml());
        self::assertNotSame($this->normalizeHtml($baseline), $this->normalizeHtml($drifted));
    }

    private function assertMatchesVisualBaseline(string $filename, string $renderedHtml): void
    {
        $baselinePath = $this->root() . '/tests/Fixtures/visual-baselines/' . $filename;
        self::assertFileExists($baselinePath, sprintf('Missing approved visual baseline %s.', $filename));

        $expected = file_get_contents($baselinePath);
        self::assertIsString($expected);

        self::assertSame(
            $this->normalizeHtml($expected),
            $this->normalizeHtml($renderedHtml),
            sprintf(
                'Visual snapshot "%s" drifted from approved baseline. Update %s only with review approval.',
                $filename,
                'tests/Fixtures/visual-baselines/' . $filename,
            ),
        );
    }

    private function normalizeHtml(string $html): string
    {
        return str_replace("\r\n", "\n", trim($html)) . "\n";
    }

    private function sampleProjection(): ReadProjection
    {
        return new ReadProjection(
            document: new DocumentModel(
                resourceType: 'question',
                resourceId: '101',
                locale: 'en',
                slug: 'php-85-shared-hosting',
                title: 'How does QuestionAnswer run on shared hosting?',
                blocks: [
                    new ContentBlock('paragraph', [
                        'text' => 'QuestionAnswer runs on standard PHP 8.5 shared hosting with MySQL 8.4 or MariaDB 10.11.',
                    ]),
                ],
                visibility: Visibility::PUBLIC,
                revisionHash: 'rev-101',
                updatedAt: '2026-12-16T12:00:00Z',
                authorName: 'Ada Lovelace',
                sources: ['https://www.php.net/releases/8.5/en.php'],
            ),
            publishedLocales: ['en'],
            metadata: ['topics' => ['php', 'shared-hosting']],
        );
    }

    /**
     * @param list<array{label: string, href: string, active: bool}> $navItems
     */
    private function renderInAppShell(string $title, string $canonical, string $innerHtml, array $navItems): string
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        return $engine->render('layouts/app', [
            'locale' => 'en',
            'dir' => 'ltr',
            'theme' => 'system',
            'title' => $title,
            'siteName' => 'QuestionAnswer',
            'canonicalUrl' => $canonical,
            'stylesheetUrl' => '/assets/app.css',
            'skipLabel' => 'Skip to main content',
            'primaryNavLabel' => 'Primary navigation',
            'mobileNavLabel' => 'Mobile navigation',
            'navItems' => $navItems,
            'content' => SafeHtml::fromSanitized($innerHtml),
            'footerText' => 'Powered by QuestionAnswer CMS',
        ]);
    }

    private function renderFeedHtml(): string
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $inner = $engine->render('questions/feed', [
            'heading' => 'Recent questions',
            'emptyMessage' => 'No questions yet.',
            'paginationLabel' => 'Question pagination',
            'nextPageLabel' => 'Next page',
            'endOfListLabel' => 'End of list.',
            'items' => [
                [
                    'projection' => $this->sampleProjection(),
                    'url' => '/questions/php-85-shared-hosting',
                    'excerpt' => 'QuestionAnswer runs on standard PHP 8.5 shared hosting with MySQL 8.4 or MariaDB 10.11.',
                    'answerCount' => 2,
                    'score' => 9,
                ],
            ],
            'nextPageUrl' => '/questions?cursor=101',
        ]);

        return $this->renderInAppShell(
            'Recent questions — QuestionAnswer',
            'https://qa.example/questions',
            $inner,
            [
                ['label' => 'Questions', 'href' => '/questions', 'active' => true],
                ['label' => 'Topics', 'href' => '/topics', 'active' => false],
                ['label' => 'Search', 'href' => '/search', 'active' => false],
            ],
        );
    }

    private function renderQuestionPageHtml(): string
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $inner = $engine->render('questions/detail', [
            'projection' => $this->sampleProjection(),
            'projectedHtml' => SafeHtml::fromSanitized(
                '<article><h1>How does QuestionAnswer run on shared hosting?</h1>'
                . '<p>QuestionAnswer runs on standard PHP 8.5 shared hosting with MySQL 8.4 or MariaDB 10.11.</p></article>',
            ),
            'feedUrl' => '/questions',
            'feedLabel' => 'All questions',
            'answerCount' => 2,
            'score' => 9,
            'topics' => ['php', 'shared-hosting'],
        ]);

        return $this->renderInAppShell(
            'How does QuestionAnswer run on shared hosting? — QuestionAnswer',
            'https://qa.example/questions/php-85-shared-hosting',
            $inner,
            [
                ['label' => 'Questions', 'href' => '/questions', 'active' => true],
                ['label' => 'Topics', 'href' => '/topics', 'active' => false],
                ['label' => 'Search', 'href' => '/search', 'active' => false],
            ],
        );
    }

    private function renderAdminShellHtml(): string
    {
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);
        $inner = $engine->render('admin/dashboard', [
            'heading' => 'Admin Dashboard',
            'metrics' => new DashboardMetrics(
                publishedQuestions: 42,
                publishedAnswers: 128,
                draftNodes: 5,
                pendingJobs: 3,
                failedJobs: 0,
                pendingModeration: 2,
                queueHealth: 'healthy',
            ),
        ]);

        return $this->renderInAppShell(
            'Admin Dashboard — QuestionAnswer',
            'https://qa.example/admin',
            $inner,
            [
                ['label' => 'Dashboard', 'href' => '/admin', 'active' => true],
                ['label' => 'Moderation', 'href' => '/admin/moderation', 'active' => false],
                ['label' => 'Users', 'href' => '/admin/users', 'active' => false],
                ['label' => 'Settings', 'href' => '/admin/settings', 'active' => false],
            ],
        );
    }
}
