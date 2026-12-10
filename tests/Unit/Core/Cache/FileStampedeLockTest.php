<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Cache\FileStampedeLock;

#[CoversClass(FileStampedeLock::class)]
final class FileStampedeLockTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qa-locks-' . bin2hex(random_bytes(8));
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

    private function lock(float $jitter = 0.0): FileStampedeLock
    {
        return new FileStampedeLock($this->directory, $jitter);
    }

    private function lockPath(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.lock';
    }

    public function testTheFirstCallerAcquiresTheLock(): void
    {
        $token = $this->lock()->acquire('page:one');

        self::assertIsString($token);
        self::assertFileExists($this->lockPath('page:one'));
    }

    public function testASecondCallerIsRefusedWhileTheLockIsHeld(): void
    {
        self::assertIsString($this->lock()->acquire('page:one'));

        self::assertNull($this->lock()->acquire('page:one'));
    }

    public function testReleasingWithTheTokenFreesTheLock(): void
    {
        $lock = $this->lock();
        $token = $lock->acquire('page:one');

        self::assertIsString($token);
        $lock->release('page:one', $token);

        self::assertFileDoesNotExist($this->lockPath('page:one'));
        self::assertIsString($this->lock()->acquire('page:one'));
    }

    public function testReleasingWithTheWrongTokenLeavesTheLockHeld(): void
    {
        $lock = $this->lock();
        $lock->acquire('page:one');

        $lock->release('page:one', 'not-the-token');

        self::assertNull($this->lock()->acquire('page:one'), 'a stale holder must not free a live lock');
    }

    public function testAnExpiredLockIsStolen(): void
    {
        self::assertIsString($this->lock()->acquire('page:one', 1));

        sleep(2);

        self::assertIsString($this->lock()->acquire('page:one'), 'a crashed holder must not wedge the cache forever');
    }

    public function testACorruptLockFileIsTreatedAsStale(): void
    {
        @mkdir($this->directory, 0775, true);
        file_put_contents($this->lockPath('page:one'), 'not-json');

        self::assertIsString($this->lock()->acquire('page:one'));
    }

    public function testTheLockDirectoryIsCreated(): void
    {
        (new FileStampedeLock($this->directory . '/nested/locks'))->acquire('page:one');

        self::assertDirectoryExists($this->directory . '/nested/locks');
    }

    public function testATtlOfZeroIsRefused(): void
    {
        self::assertNull($this->lock()->acquire('page:one', 0));
    }

    public function testLocksAreIndependentPerKey(): void
    {
        self::assertIsString($this->lock()->acquire('page:one'));
        self::assertIsString($this->lock()->acquire('page:two'));
    }

    public function testCurrentReportsALiveLockOnly(): void
    {
        $lock = $this->lock();

        self::assertNull($lock->current('page:one'));

        $token = $lock->acquire('page:one', 60);
        self::assertIsString($token);

        $current = $lock->current('page:one');
        self::assertIsArray($current);
        self::assertSame($token, $current['token']);
    }

    public function testTheLockTtlCarriesJitter(): void
    {
        $lock = new FileStampedeLock($this->directory, 1.0);

        $lock->acquire('page:one', 100);

        $current = $lock->current('page:one');
        self::assertIsArray($current);

        $now = time();
        self::assertGreaterThanOrEqual($now + 100, $current['expires']);
        self::assertLessThanOrEqual($now + 200, $current['expires']);
    }

    public function testWithJitterOffTheTtlIsExact(): void
    {
        $lock = $this->lock();
        $lock->acquire('page:one', 100);

        $current = $lock->current('page:one');
        self::assertIsArray($current);

        $now = time();
        self::assertGreaterThanOrEqual($now + 99, $current['expires']);
        self::assertLessThanOrEqual($now + 101, $current['expires']);
    }
}
