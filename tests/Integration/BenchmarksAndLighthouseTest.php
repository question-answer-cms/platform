<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Enforces v1.0 shared-hosting benchmark, asset byte, and Lighthouse evidence gates (REL-003, SEC-J-01).
 */
#[Group('release')]
final class BenchmarksAndLighthouseTest extends TestCase
{
    private const MAX_CSS_GZIP_BYTES = 20480; // 20 KB
    private const MAX_JS_GZIP_BYTES = 30720; // 30 KB
    private const MAX_PAGE_GZIP_BYTES = 102400; // 100 KB

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testBaselineBenchmarkJsonMeetsStageAndZeroQueryBudgets(): void
    {
        $baselinePath = $this->root . '/benchmarks/baseline.json';
        self::assertFileExists($baselinePath);

        /** @var array<string, mixed> $baseline */
        $baseline = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($baseline['environment'] ?? null);
        self::assertIsArray($baseline['scenarios'] ?? null);

        $byName = [];
        foreach ($baseline['scenarios'] as $scenario) {
            self::assertIsArray($scenario);
            $name = (string) ($scenario['name'] ?? '');
            self::assertNotSame('', $name);
            $byName[$name] = $scenario;

            // Every cached/framework micro-benchmark scenario must issue zero DB queries.
            self::assertSame(0, (int) ($scenario['queries'] ?? -1), $name . ' must issue 0 queries.');
        }

        self::assertArrayHasKey('cache.read', $byName);
        self::assertArrayHasKey('route.match', $byName);
        self::assertArrayHasKey('middleware.chain', $byName);

        // Enforce PERFORMANCE.md stage budgets on baseline reference numbers.
        self::assertLessThanOrEqual(1.0, (float) $byName['cache.read']['p95_ms'], 'cache.read p95 must stay <= 1.0 ms.');
        self::assertLessThanOrEqual(0.3, (float) $byName['route.match']['p95_ms'], 'route.match p95 must stay <= 0.3 ms.');
    }

    public function testShippedAssetsAndBaselinePagesMeetPerformanceBudgetsWithZeroThirdPartyRequests(): void
    {
        $cssBytes = $this->gzipTotalBytes([
            $this->root . '/public/assets/app.css',
            $this->root . '/public/assets/rtl-icons.css',
        ]);
        $jsBytes = $this->gzipTotalBytes([
            $this->root . '/public/assets/dialog-and-theme.js',
            $this->root . '/public/assets/pwa-register.js',
            $this->root . '/public/assets/thread-composer.js',
        ]);

        $budgetErrors = $this->evaluateAssetBudgets($cssBytes, $jsBytes, $cssBytes + $jsBytes + $this->gzipTotalBytes([
            $this->root . '/tests/Fixtures/visual-baselines/feed.html',
        ]), 0);
        self::assertSame([], $budgetErrors);

        foreach (['feed.html', 'question-page.html', 'admin-shell.html'] as $fixture) {
            $html = (string) file_get_contents($this->root . '/tests/Fixtures/visual-baselines/' . $fixture);
            $pageTotal = $cssBytes + $jsBytes + strlen((string) gzencode($html, 9));
            $thirdParty = $this->countExternalBlockingAssets($html);

            self::assertSame(
                [],
                $this->evaluateAssetBudgets($cssBytes, $jsBytes, $pageTotal, $thirdParty),
                'Budget failure on ' . $fixture,
            );
        }
    }

    public function testBenchmarksAndLighthouseReportRecordsRequiredEnvironmentsPagesAndCaveats(): void
    {
        $reportPath = $this->root . '/docs/BENCHMARKS_AND_LIGHTHOUSE.md';
        self::assertFileExists($reportPath);

        $report = (string) file_get_contents($reportPath);
        $missing = $this->validateBenchmarkReportCompleteness($report);

        self::assertSame([], $missing, 'Benchmark & Lighthouse report missing required sections: ' . implode(', ', $missing));
    }

    public function testBudgetAndReportValidatorsFailClosedOnViolations(): void
    {
        // Negative test 1 (SEC-J-01): over-budget CSS, JS, page bytes, and external third-party request refused.
        $errors = $this->evaluateAssetBudgets(
            cssBytes: self::MAX_CSS_GZIP_BYTES + 1,
            jsBytes: self::MAX_JS_GZIP_BYTES + 1,
            pageBytes: self::MAX_PAGE_GZIP_BYTES + 1,
            thirdPartyRequests: 1,
        );
        self::assertCount(4, $errors, 'All four budget violations must fail closed.');

        // Negative test 2: external third-party script/stylesheet detection.
        $externalHtml = '<head><link rel="stylesheet" href="https://cdn.example/fonts.css"><script src="https://cdn.example/a.js"></script></head>';
        self::assertSame(2, $this->countExternalBlockingAssets($externalHtml));

        // Negative test 3: incomplete benchmark report missing shared host, topic page, or misses section fails closed.
        $incompleteReport = "# Incomplete\nReference environment only.\n| **feed** | 100 |";
        $missing = $this->validateBenchmarkReportCompleteness($incompleteReport);
        self::assertContains('shared-host environment details', $missing);
        self::assertContains('Lighthouse report for question page', $missing);
        self::assertContains('Lighthouse report for search page', $missing);
        self::assertContains('Lighthouse report for topic page', $missing);
        self::assertContains('misses/caveats with reasons', $missing);
    }

    /**
     * @param list<string> $paths
     */
    private function gzipTotalBytes(array $paths): int
    {
        $total = 0;
        foreach ($paths as $path) {
            self::assertFileExists($path);
            $encoded = gzencode((string) file_get_contents($path), 9);
            self::assertIsString($encoded);
            $total += strlen($encoded);
        }

        return $total;
    }

    /**
     * @return list<string>
     */
    private function evaluateAssetBudgets(
        int $cssBytes,
        int $jsBytes,
        int $pageBytes,
        int $thirdPartyRequests,
    ): array {
        $errors = [];
        if ($cssBytes > self::MAX_CSS_GZIP_BYTES) {
            $errors[] = sprintf('CSS gzip %d exceeds 20 KB budget (%d).', $cssBytes, self::MAX_CSS_GZIP_BYTES);
        }
        if ($jsBytes > self::MAX_JS_GZIP_BYTES) {
            $errors[] = sprintf('JS gzip %d exceeds 30 KB budget (%d).', $jsBytes, self::MAX_JS_GZIP_BYTES);
        }
        if ($pageBytes > self::MAX_PAGE_GZIP_BYTES) {
            $errors[] = sprintf('Page gzip %d exceeds 100 KB budget (%d).', $pageBytes, self::MAX_PAGE_GZIP_BYTES);
        }
        if ($thirdPartyRequests > 0) {
            $errors[] = sprintf('Mandatory third-party requests (%d) must be 0.', $thirdPartyRequests);
        }

        return $errors;
    }

    private function countExternalBlockingAssets(string $html): int
    {
        preg_match_all('/<(?:script[^>]+src|link[^>]+rel="stylesheet"[^>]+href)="https?:\/\//i', $html, $matches);

        return count($matches[0]);
    }

    /**
     * @return list<string>
     */
    private function validateBenchmarkReportCompleteness(string $report): array
    {
        $missing = [];
        if (!str_contains($report, 'Reference environment')) {
            $missing[] = 'reference environment details';
        }
        if (!str_contains($report, 'Shared-hosting baseline')) {
            $missing[] = 'shared-host environment details';
        }
        foreach (['feed', 'question', 'search', 'topic'] as $page) {
            if (!str_contains($report, '**' . $page . '**')) {
                $missing[] = 'Lighthouse report for ' . $page . ' page';
            }
        }
        if (!str_contains($report, 'Misses, variances, and caveats')) {
            $missing[] = 'misses/caveats with reasons';
        }

        return $missing;
    }
}
