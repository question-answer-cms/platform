<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Cache\AtomicFileCache;
use QuestionAnswer\Core\Cache\FileStampedeLock;
use QuestionAnswer\Core\Cache\SingleFlight;
use RuntimeException;

#[CoversClass(SingleFlight::class)]
#[CoversClass(AtomicFileCache::class)]
final class SingleFlightTest extends TestCase
{
    private string $cacheDirectory = '';

    private string $lockDirectory = '';

    private int $computations = 0;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $this->cacheDirectory = sys_get_temp_dir() . '/qa-sf-cache-' . $suffix;
        $this->lockDirectory = sys_get_temp_dir() . '/qa-sf-locks-' . $suffix;
        $this->computations = 0;
    }

    protected function tearDown(): void
    {
        foreach ([$this->cacheDirectory, $this->lockDirectory] as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo) {
                    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
                }
            }

            @rmdir($directory);
        }
    }

    private function cache(): AtomicFileCache
    {
        return new AtomicFileCache($this->cacheDirectory, jitterRatio: 0.0);
    }

    private function flight(?AtomicFileCache $cache = null): SingleFlight
    {
        return new SingleFlight(
            $cache ?? $this->cache(),
            new FileStampedeLock($this->lockDirectory),
            pollMs: 10,
            maxWaitMs: 200,
        );
    }

    /**
     * @return callable(): string
     */
    private function compute(string $value): callable
    {
        return function () use ($value): string {
            $this->computations++;

            return $value;
        };
    }

    public function testAColdReadComputesOnceAndCaches(): void
    {
        $flight = $this->flight();

        self::assertSame('first', $flight->remember('page:one', 60, $this->compute('first')));
        self::assertSame(1, $this->computations);

        self::assertSame('first', $flight->remember('page:one', 60, $this->compute('second')));
        self::assertSame(1, $this->computations, 'a fresh entry must not recompute');
    }

    public function testAFreshEntryIsServedWithoutTheLock(): void
    {
        $this->cache()->set('page:one', 'cached', 60);

        self::assertSame('cached', $this->flight()->remember('page:one', 60, $this->compute('computed')));
        self::assertSame(0, $this->computations);
        self::assertNull((new FileStampedeLock($this->lockDirectory))->current('page:one'));
    }

    public function testAStaleEntryIsServedWhileSomebodyElseHoldsTheLock(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:one', 'stale-value', 1, [], 60);

        sleep(2);

        self::assertTrue($cache->isStale('page:one'), 'the entry must be in its stale window');

        // Another request holds the lock, as if it were already recomputing.
        $holder = new FileStampedeLock($this->lockDirectory);
        self::assertIsString($holder->acquire('page:one', 30));

        self::assertSame(
            'stale-value',
            $this->flight($cache)->remember('page:one', 60, $this->compute('recomputed')),
            'a waiter must get the stale page rather than stampede the database'
        );
        self::assertSame(0, $this->computations);
    }

    public function testAColdWaiterComputesAfterItsBoundedWait(): void
    {
        // A lock held by a process that never writes: the waiter must not block indefinitely.
        $holder = new FileStampedeLock($this->lockDirectory);
        self::assertIsString($holder->acquire('page:one', 30));

        $started = microtime(true);
        $value = $this->flight()->remember('page:one', 60, $this->compute('computed'));
        $elapsed = (microtime(true) - $started) * 1000;

        self::assertSame('computed', $value);
        self::assertGreaterThanOrEqual(150, $elapsed, 'the waiter must have waited its bound first');
        self::assertLessThan(2000, $elapsed, 'and must not wait forever');
        self::assertSame(1, $this->computations);
    }

    public function testTheLockIsReleasedEvenWhenComputingThrows(): void
    {
        $flight = $this->flight();

        try {
            $flight->remember('page:one', 60, static function (): never {
                throw new RuntimeException('compute failed');
            });
            self::fail('the exception must propagate');
        } catch (RuntimeException) {
            // expected
        }

        self::assertFalse(
            (new FileStampedeLock($this->lockDirectory))->current('page:one') !== null,
            'a failed computation must not leave the cache wedged'
        );
        self::assertSame('recovered', $flight->remember('page:one', 60, $this->compute('recovered')));
    }

    public function testAnExpiredLockDoesNotBlockRecomputation(): void
    {
        $lock = new FileStampedeLock($this->lockDirectory, 0.0);
        self::assertIsString($lock->acquire('page:one', 1));

        sleep(2);

        self::assertSame('computed', $this->flight()->remember('page:one', 60, $this->compute('computed')));
        self::assertSame(1, $this->computations);
    }

    public function testStaleDataIsRecomputedByTheLockHolder(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:one', 'stale-value', 1, [], 60);

        sleep(2);

        $value = $this->flight($cache)->remember('page:one', 60, $this->compute('fresh-value'));

        self::assertSame('fresh-value', $value);
        self::assertSame(1, $this->computations);
        self::assertFalse($cache->isStale('page:one'));
    }

    public function testTagsAreAppliedWhenTheValueIsStored(): void
    {
        $cache = $this->cache();

        $this->flight($cache)->remember('page:one', 60, $this->compute('tagged'), ['questions']);

        self::assertSame('tagged', $cache->get('page:one'));

        $cache->invalidateTags(['questions']);

        self::assertNull($cache->get('page:one'));
    }

    public function testWouldComputeReportsWhenRecomputationIsNeeded(): void
    {
        $flight = $this->flight();

        self::assertTrue($flight->wouldCompute('page:one'));

        $this->cache()->set('page:one', 'cached', 60);

        self::assertFalse($this->flight()->wouldCompute('page:one'));
    }

    public function testTwoColdReadersDoNotBothCompute(): void
    {
        // The second reader runs while the first holds the lock, which is what a concurrent cold
        // read looks like from inside one process.
        $flight = $this->flight();
        $innerComputed = 0;

        $value = $flight->remember('page:one', 60, function () use ($flight, &$innerComputed): string {
            $this->computations++;

            $inner = $flight->remember('page:one', 60, function () use (&$innerComputed): string {
                $innerComputed++;

                return 'inner';
            });

            self::assertSame('inner', $inner, 'the waiter falls back to computing rather than failing');

            return 'outer';
        });

        self::assertSame('outer', $value);
        self::assertSame(1, $this->computations);
        self::assertSame(1, $innerComputed, 'the inner reader could not take the lock and computed once');
    }
}
