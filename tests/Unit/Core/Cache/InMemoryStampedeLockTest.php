<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Cache;

use PHPUnit\Framework\Attributes\CoversClass;
use QuestionAnswer\Contracts\Cache\StampedeLock;
use QuestionAnswer\Core\Cache\InMemoryStampedeLock;
use QuestionAnswer\Tests\Contract\Cache\StampedeLockContractTestCase;

#[CoversClass(InMemoryStampedeLock::class)]
final class InMemoryStampedeLockTest extends StampedeLockContractTestCase
{
    private ?InMemoryStampedeLock $lock = null;

    protected function createLock(): StampedeLock
    {
        return $this->shared();
    }

    protected function resetLock(): void
    {
        $this->shared()->clear();
    }

    private function shared(): InMemoryStampedeLock
    {
        return $this->lock ??= new InMemoryStampedeLock();
    }

    public function testIsLockedReportsTheCurrentHolder(): void
    {
        $lock = $this->shared();

        self::assertFalse($lock->isLocked('page:one'));

        $lock->acquire('page:one', 60);

        self::assertTrue($lock->isLocked('page:one'));

        $lock->clear();

        self::assertFalse($lock->isLocked('page:one'));
    }

    public function testATtlOfZeroIsRefused(): void
    {
        self::assertNull($this->shared()->acquire('page:one', 0));
    }

    public function testAnExpiredLockIsNotReportedAsHeld(): void
    {
        $lock = $this->shared();
        $lock->acquire('page:one', 1);

        sleep(2);

        self::assertFalse($lock->isLocked('page:one'));
    }
}
