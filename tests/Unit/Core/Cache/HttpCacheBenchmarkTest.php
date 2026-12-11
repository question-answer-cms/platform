<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Core\Cache\AtomicFileCache;
use QuestionAnswer\Core\Cache\HttpCacheBenchmark;
use QuestionAnswer\Core\Cache\L1PageCache;
use QuestionAnswer\Core\Cache\PageCachePolicy;

#[CoversClass(HttpCacheBenchmark::class)]
final class HttpCacheBenchmarkTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-httpcache-bench-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
        }

        @rmdir($this->directory);
    }

    private function benchmark(): HttpCacheBenchmark
    {
        return new HttpCacheBenchmark(new L1PageCache(
            new AtomicFileCache($this->directory, jitterRatio: 0.0),
            new PageCachePolicy(),
        ));
    }

    private function request(): Request
    {
        return new Request(method: 'GET', path: '/questions/42');
    }

    public function testItReportsCachedAndUncachedPercentiles(): void
    {
        $result = $this->benchmark()->run(
            $this->request(),
            'en',
            static function (): string {
                // A "renderer" with a realistic cost, so the cache has something to save.
                usleep(2000);

                return '<html>' . str_repeat('x', 512) . '</html>';
            },
            iterations: 20,
            warmup: 2,
        );

        self::assertSame(20, $result['iterations']);
        self::assertGreaterThan(0.0, $result['cached_p95_ms']);
        self::assertGreaterThanOrEqual(0.2, $result['uncached_p50_ms'], 'the renderer costs about 2 ms per call');
        self::assertGreaterThan(
            $result['cached_p95_ms'],
            $result['uncached_p95_ms'],
            'the whole point of the cache is that the cached p95 is lower'
        );
        self::assertGreaterThan(1.5, $result['speedup']);
    }

    public function testTheUncachedPathCallsTheRendererEveryTime(): void
    {
        $calls = 0;

        $this->benchmark()->run(
            $this->request(),
            'en',
            static function () use (&$calls): string {
                $calls++;

                return '<html>page</html>';
            },
            iterations: 5,
            warmup: 1,
        );

        // 1 priming call + 1 warm-up call + 5 measured calls.
        self::assertSame(7, $calls);
    }

    public function testAnIterationCountBelowOneIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->benchmark()->run($this->request(), 'en', static fn (): string => 'x', iterations: 0);
    }
}
