<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Core\Cache\AtomicFileCache;
use QuestionAnswer\Tests\Contract\Cache\CacheStoreContractTestCase;
use stdClass;

#[CoversClass(AtomicFileCache::class)]
final class AtomicFileCacheTest extends CacheStoreContractTestCase
{
    private string $directory = '';

    private ?AtomicFileCache $cache = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-filecache-' . bin2hex(random_bytes(8));
        $this->cache = null;

        parent::setUp();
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

    protected function createStore(): TaggedCache
    {
        return $this->cache();
    }

    protected function resetStore(): void
    {
        $this->cache()->clear();
    }

    private function cache(): AtomicFileCache
    {
        // Jitter off: the contract suite asserts that a TTL means a TTL, and jitter has its own
        // tests in CacheJitterTest. Leaving it on made the expiry test flaky in CI, where the
        // second-granularity clock plus up to a second of jitter could outlive a two-second sleep.
        return $this->cache ??= new AtomicFileCache($this->directory, jitterRatio: 0.0);
    }

    /**
     * The entry path is an implementation detail, but the layout is part of what this test pins.
     */
    private function entryPath(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }

    public function testItWritesUnderTheConfiguredDirectory(): void
    {
        $this->cache()->set('page:one', 'value', 60);

        self::assertFileExists($this->entryPath('page:one'));
    }

    public function testNoTemporaryFileIsLeftBehind(): void
    {
        $cache = $this->cache();

        for ($i = 0; $i < 5; $i++) {
            $cache->set('page:' . $i, 'value' . $i, 60);
        }

        $leftovers = glob($this->directory . DIRECTORY_SEPARATOR . '*.tmp') ?: [];

        self::assertSame([], $leftovers);
    }

    public function testAFileModeOfReadOnlyForGroupIsApplied(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX file modes are not meaningful on Windows.');
        }

        $this->cache()->set('page:one', 'value', 60);

        clearstatcache(true, $this->entryPath('page:one'));

        self::assertSame(0640, fileperms($this->entryPath('page:one')) & 0777);
    }

    public function testACorruptedEntryIsAMissAndIsRemoved(): void
    {
        $cache = $this->cache();
        $cache->set('page:one', 'value', 60);

        file_put_contents($this->entryPath('page:one'), '{"fresh": 1, "value": ');

        self::assertNull($cache->get('page:one'), 'a damaged file must be a miss, not an exception');
        self::assertFileDoesNotExist($this->entryPath('page:one'), 'the damaged file is dropped so it cannot keep failing');
    }

    public function testAValidJsonFileWithoutTheExpectedShapeIsAMiss(): void
    {
        $cache = $this->cache();

        $path = $this->entryPath('page:one');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, '{"hello": "world"}');

        self::assertNull($cache->get('page:one'));
    }

    public function testAPartialTemporaryWriteNeverBecomesVisible(): void
    {
        $cache = $this->cache();
        $cache->set('page:one', 'committed', 60);

        // A crashed writer leaves its temporary file behind; the entry must still be the committed one.
        file_put_contents($this->entryPath('page:one') . '.123.abcd.tmp', '{"fresh":');

        self::assertSame('committed', $cache->get('page:one'));
    }

    public function testAnObjectCannotBeStored(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache()->set('page:one', new stdClass(), 60);
    }

    public function testAnObjectNestedInsideAnArrayCannotBeStored(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache()->set('page:one', ['inner' => new stdClass()], 60);
    }

    public function testAValueThatCannotBeEncodedIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache()->set('page:one', ['bytes' => "\xB1\x31"], 60);
    }

    public function testScalarsAndNullAreStorable(): void
    {
        $cache = $this->cache();

        self::assertTrue($cache->set('page:int', 42, 60));
        self::assertTrue($cache->set('page:float', 1.5, 60));
        self::assertTrue($cache->set('page:bool', false, 60));
        self::assertTrue($cache->set('page:null', null, 60));

        self::assertSame(42, $cache->get('page:int'));
        self::assertSame(1.5, $cache->get('page:float'));
        self::assertFalse($cache->get('page:bool'));
        self::assertNull($cache->get('page:null'));
        self::assertTrue($cache->has('page:null'), 'a stored null is present, unlike a missing key');
    }

    public function testConcurrentWritersLeaveOneValidEntry(): void
    {
        $first = new AtomicFileCache($this->directory);
        $second = new AtomicFileCache($this->directory);

        for ($i = 0; $i < 25; $i++) {
            $first->set('page:hot', 'first-' . $i, 60);
            self::assertContains($second->get('page:hot'), [null, 'first-' . $i, 'second-' . $i]);

            $second->set('page:hot', 'second-' . $i, 60);
            self::assertContains($second->get('page:hot'), ['first-' . $i, 'second-' . $i]);
        }

        self::assertSame('second-24', $second->get('page:hot'));
        self::assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*.tmp') ?: []);
    }

    public function testTagInvalidationIsSharedAcrossInstances(): void
    {
        $writer = new AtomicFileCache($this->directory);
        $reader = new AtomicFileCache($this->directory);

        $writer->setWithTags('page:one', 'value', 60, ['questions']);

        self::assertSame('value', $reader->get('page:one'));

        $writer->invalidateTags(['questions']);

        self::assertNull($reader->get('page:one'), 'invalidation must be visible to every process, not just the writer');
    }

    public function testAStaleEntryIsServedAfterTheFreshWindow(): void
    {
        $cache = new AtomicFileCache($this->directory);
        $cache->setWithTags('page:stale', 'value', 1, ['questions'], 60);

        sleep(2);

        self::assertSame('value', (new AtomicFileCache($this->directory))->get('page:stale'));
    }

    public function testClearRemovesEntriesAndTags(): void
    {
        $cache = $this->cache();
        $cache->set('page:one', 'a', 60);
        $cache->setWithTags('page:two', 'b', 60, ['questions']);

        $cache->clear();

        self::assertNull($cache->get('page:one'));
        self::assertNull($cache->get('page:two'));
        self::assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*.json') ?: []);
    }

    public function testAnInvalidKeyIsRefusedBeforeAnyFileIsTouched(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cache()->set('page/../../etc/passwd', 'value', 60);
    }

    public function testItExposesItsDirectory(): void
    {
        self::assertSame($this->directory, $this->cache()->directory());
    }
}
