<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Cache\AtomicFileCache;

#[CoversClass(AtomicFileCache::class)]
final class CacheJitterTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-jitter-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/*') ?: [] as $path) {
            @unlink($path);
        }

        @rmdir($this->directory);
    }

    /**
     * @return array{fresh: int, stale: int}
     */
    private function storedTimes(string $key): array
    {
        $path = $this->directory . '/' . hash('sha256', $key) . '.json';
        /** @var array{fresh: int, stale: int} $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function testTheDefaultJitterIsAtMostTenPercentOfTheTtl(): void
    {
        $cache = new AtomicFileCache($this->directory);

        self::assertLessThanOrEqual(1, $cache->jitterSeconds(1), 'a one-second TTL rounds up to at most one second of jitter');
        self::assertGreaterThanOrEqual(0, $cache->jitterSeconds(100));
        self::assertLessThanOrEqual(10, $cache->jitterSeconds(100));
        self::assertLessThanOrEqual(1, $cache->jitterSeconds(10));
    }

    public function testJitterCanBeSwitchedOff(): void
    {
        $cache = new AtomicFileCache($this->directory, jitterRatio: 0.0);

        self::assertSame(0, $cache->jitterSeconds(3600));

        $before = time();
        $cache->set('page:exact', 'value', 100);

        $stored = $this->storedTimes('page:exact');

        self::assertGreaterThanOrEqual($before + 100, $stored['fresh']);
        self::assertLessThanOrEqual($before + 101, $stored['fresh'], 'with jitter off the TTL is exact');
    }

    public function testTheStoredExpiryIncludesTheJitter(): void
    {
        $cache = new AtomicFileCache($this->directory, jitterRatio: 0.5);

        $before = time();
        $cache->set('page:jittered', 'value', 100);

        $stored = $this->storedTimes('page:jittered');

        self::assertGreaterThanOrEqual($before + 100, $stored['fresh']);
        self::assertLessThanOrEqual($before + 150, $stored['fresh']);
    }

    public function testTheStaleWindowStartsAfterTheJitteredFreshWindow(): void
    {
        $cache = new AtomicFileCache($this->directory, jitterRatio: 0.0);

        $cache->setWithTags('page:stale', 'value', 100, ['questions'], 60);

        $stored = $this->storedTimes('page:stale');

        self::assertSame($stored['fresh'] + 60, $stored['stale']);
    }

    public function testAnOutOfRangeJitterRatioIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AtomicFileCache($this->directory, jitterRatio: 1.5);
    }

    public function testANegativeJitterRatioIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AtomicFileCache($this->directory, jitterRatio: -0.1);
    }

    public function testJitterSpreadsACohortOfEntriesWrittenTogether(): void
    {
        $cache = new AtomicFileCache($this->directory, jitterRatio: 0.5);

        $expiries = [];

        for ($i = 0; $i < 20; $i++) {
            $cache->set('page:' . $i, 'value', 1000);
            $expiries[] = $this->storedTimes('page:' . $i)['fresh'];
        }

        self::assertGreaterThan(
            1,
            count(array_unique($expiries)),
            'without jitter a cohort written together would all expire in the same second'
        );
    }
}
