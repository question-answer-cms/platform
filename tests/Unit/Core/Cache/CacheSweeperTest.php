<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Cache\AtomicFileCache;
use QuestionAnswer\Core\Cache\CacheSweeper;
use QuestionAnswer\Core\Cache\CacheSweepReport;

#[CoversClass(CacheSweeper::class)]
#[CoversClass(CacheSweepReport::class)]
#[CoversClass(AtomicFileCache::class)]
final class CacheSweeperTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-sweep-' . bin2hex(random_bytes(8));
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

    private function cache(): AtomicFileCache
    {
        // Jitter off, so a TTL in a test means what it says.
        return new AtomicFileCache($this->directory, jitterRatio: 0.0);
    }

    /**
     * @return list<string>
     */
    private function jsonFiles(): array
    {
        return glob($this->directory . '/*.json') ?: [];
    }

    public function testASweepOfAMissingDirectoryDoesNothing(): void
    {
        $report = (new CacheSweeper($this->directory . '/absent'))->sweep();

        self::assertSame(0, $report->inspected);
        self::assertSame(0, $report->removed);
        self::assertFalse($report->deferred);
    }

    public function testAFreshEntrySurvivesASweep(): void
    {
        $this->cache()->set('page:fresh', 'value', 300);

        $report = (new CacheSweeper($this->directory))->sweep();

        self::assertSame(1, $report->inspected);
        self::assertSame(0, $report->removed);
        self::assertSame('value', $this->cache()->get('page:fresh'));
    }

    public function testAnExpiredEntryIsRemoved(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:dead', 'value', 1, []);

        sleep(2);

        $report = (new CacheSweeper($this->directory))->sweep();

        self::assertSame(1, $report->removed);
        self::assertSame([], $this->jsonFiles(), 'the file must be gone from disk, not just unreadable');
    }

    public function testAStaleEntryInsideItsWindowSurvives(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:stale', 'value', 1, ['questions'], 300);

        sleep(2);

        $report = (new CacheSweeper($this->directory))->sweep();

        self::assertSame(0, $report->removed);
        self::assertSame('value', $cache->get('page:stale'));
    }

    public function testASweepIsBoundedByTheInspectionLimit(): void
    {
        $cache = $this->cache();

        for ($i = 0; $i < 10; $i++) {
            $cache->setWithTags('page:' . $i, 'value' . $i, 1, []);
        }

        sleep(2);

        $report = (new CacheSweeper($this->directory))->sweep(limit: 3);

        self::assertSame(3, $report->inspected);
        self::assertTrue($report->deferred, 'stopping at the bound is a deferral, not a failure');
        self::assertCount(7, $this->jsonFiles());
    }

    public function testRepeatedSweepsDrainTheCache(): void
    {
        $cache = $this->cache();

        for ($i = 0; $i < 6; $i++) {
            $cache->setWithTags('page:' . $i, 'value' . $i, 1, []);
        }

        sleep(2);

        $sweeper = new CacheSweeper($this->directory);
        $totalRemoved = 0;

        for ($run = 0; $run < 6; $run++) {
            $report = $sweeper->sweep(limit: 2);
            $totalRemoved += $report->removed;

            if (!$report->deferred && $report->inspected === 0) {
                break;
            }
        }

        self::assertSame(6, $totalRemoved);
        self::assertSame([], $this->jsonFiles());
    }

    public function testASweepStopsWhenTheTimeBudgetIsSpent(): void
    {
        $this->cache()->set('page:one', 'value', 300);

        $report = (new CacheSweeper($this->directory))->sweep(limit: 100, timeBudgetMs: 0);

        self::assertSame(0, $report->inspected, 'a zero budget means the deadline has already passed');
        self::assertTrue($report->deferred);
    }

    public function testACorruptedFileIsRemovedBecauseItCanNeverBeValidAgain(): void
    {
        $this->cache()->set('page:one', 'value', 300);

        $path = $this->jsonFiles()[0];
        file_put_contents($path, '{"fresh": 1, "value": ');

        $report = (new CacheSweeper($this->directory))->sweep();

        self::assertSame(1, $report->removed);
        self::assertFileDoesNotExist($path);
    }

    public function testTheTagDirectoryIsNotSwept(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:one', 'value', 1, ['questions']);
        $cache->invalidateTags(['questions']);

        sleep(2);

        (new CacheSweeper($this->directory))->sweep();

        self::assertDirectoryExists($this->directory . '/tags', 'tag versions must survive the sweep');
        self::assertNotSame([], glob($this->directory . '/tags/*.json') ?: []);
    }

    public function testTheLimitMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CacheSweeper($this->directory))->sweep(limit: 0);
    }
}
