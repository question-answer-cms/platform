<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Cache\AtomicFileCache;

/**
 * The tag mechanism's structural promises: versioning, not an index.
 *
 * The contract suite covers behaviour. These tests cover the shape of the data on disk, because a
 * tag-to-key index would still pass every behavioural test while making every write rewrite a
 * shared structure — the cost this design exists to avoid.
 */
#[CoversClass(AtomicFileCache::class)]
final class TagInvalidationTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-tags-' . bin2hex(random_bytes(8));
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
        return new AtomicFileCache($this->directory, jitterRatio: 0.0);
    }

    /**
     * @return list<string>
     */
    private function tagFiles(): array
    {
        return glob($this->directory . '/tags/*.json') ?: [];
    }

    public function testWritingAnEntryDoesNotCreateATagIndex(): void
    {
        $this->cache()->setWithTags('page:a', 'value', 60, ['question:42', 'tag:php']);

        self::assertSame(
            [],
            $this->tagFiles(),
            'a write must not touch shared tag state; an index would be rewritten on every write'
        );
    }

    public function testInvalidatingCreatesAVersionFileRatherThanAKeyList(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:a', 'value', 60, ['question:42']);
        $cache->invalidateTags(['question:42']);

        $files = $this->tagFiles();
        self::assertCount(1, $files);

        /** @var array<string, mixed> $stored */
        $stored = json_decode((string) file_get_contents($files[0]), true, 4, JSON_THROW_ON_ERROR);

        self::assertSame(['v'], array_keys($stored), 'the tag file holds a version, not a list of keys');
        self::assertIsInt($stored['v']);
    }

    public function testTheVersionAdvancesByAtLeastOnePerInvalidation(): void
    {
        $cache = $this->cache();

        $cache->invalidateTags(['question:42']);
        $first = $cache->tagVersionOf('question:42');

        $cache->invalidateTags(['question:42']);
        $second = $cache->tagVersionOf('question:42');

        self::assertGreaterThan($first, $second, 'a lost increment would let an entry survive an invalidation');
    }

    public function testTheVersionIsNeverBehindWallClockTime(): void
    {
        $cache = $this->cache();

        $cache->invalidateTags(['question:42']);

        self::assertGreaterThanOrEqual(
            time() - 1,
            $cache->tagVersionOf('question:42'),
            'deriving the version from time keeps concurrent writers moving forward, not backward'
        );
    }

    public function testTheVersionNeverDecreasesEvenAcrossManyInvalidations(): void
    {
        $cache = $this->cache();
        $versions = [];

        for ($i = 0; $i < 5; $i++) {
            $cache->invalidateTags(['question:42']);
            $versions[] = $cache->tagVersionOf('question:42');
        }

        $sorted = $versions;
        sort($sorted);

        self::assertSame($sorted, $versions, 'versions must be monotonic');
        self::assertCount(5, array_unique($versions), 'each invalidation must move the version');
    }

    public function testInvalidatingOneTagLeavesAnotherTagsVersionUntouched(): void
    {
        $cache = $this->cache();

        $cache->invalidateTags(['tag:php']);
        $before = $cache->tagVersionOf('tag:php');

        $cache->invalidateTags(['question:42']);

        self::assertSame($before, $cache->tagVersionOf('tag:php'));
    }

    public function testAnInvalidationByOneInstanceRetiresEntriesForAnother(): void
    {
        $writer = new AtomicFileCache($this->directory, jitterRatio: 0.0);
        $reader = new AtomicFileCache($this->directory, jitterRatio: 0.0);

        $writer->setWithTags('page:a', 'value', 3600, ['question:42'], 3600);
        self::assertSame('value', $reader->get('page:a'));

        $writer->invalidateTags(['question:42']);

        self::assertNull($reader->get('page:a'), 'invalidation is shared state, not per-process');
        self::assertFalse($reader->has('page:a'));
    }

    public function testAnEntryWrittenAfterInvalidationIsServedAgain(): void
    {
        $cache = $this->cache();

        $cache->invalidateTags(['question:42']);
        $cache->setWithTags('page:a', 'fresh', 60, ['question:42']);

        self::assertSame('fresh', $cache->get('page:a'));
    }

    public function testInvalidatingATagThatWasNeverUsedIsHarmless(): void
    {
        $cache = $this->cache();
        $cache->setWithTags('page:a', 'value', 60, ['tag:php']);

        $cache->invalidateTags(['question:42']);

        self::assertSame('value', $cache->get('page:a'));
    }

    public function testAnInvalidTagNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->cache()->invalidateTags(['tag with spaces']);
    }
}
