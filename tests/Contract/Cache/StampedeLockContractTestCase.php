<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Contract\Cache;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Cache\StampedeLock;

/**
 * The behaviour every `StampedeLock` adapter must share.
 *
 * The important contract is not "two callers cannot both acquire" — it is that **release is
 * token-guarded**. A worker that overran its TTL must not delete the lock a second worker now
 * holds, or a third caller would be let in while the second is still working.
 */
abstract class StampedeLockContractTestCase extends TestCase
{
    abstract protected function createLock(): StampedeLock;

    abstract protected function resetLock(): void;

    protected function setUp(): void
    {
        $this->resetLock();
    }

    private function lock(): StampedeLock
    {
        return $this->createLock();
    }

    public function testTheFirstCallerAcquiresAToken(): void
    {
        $token = $this->lock()->acquire('page:one');

        self::assertIsString($token);
        self::assertNotSame('', $token);
    }

    public function testASecondCallerIsRefusedWhileTheLockIsHeld(): void
    {
        self::assertIsString($this->lock()->acquire('page:one'));

        self::assertNull($this->lock()->acquire('page:one'), 'the second caller must wait for the cache');
    }

    public function testReleasingWithTheTokenFreesTheLock(): void
    {
        $lock = $this->lock();
        $token = $lock->acquire('page:one');

        self::assertIsString($token);

        $lock->release('page:one', $token);

        self::assertIsString($this->lock()->acquire('page:one'));
    }

    public function testReleasingWithTheWrongTokenDoesNotFreeTheLock(): void
    {
        $lock = $this->lock();
        $lock->acquire('page:one');

        $lock->release('page:one', 'not-the-token');

        self::assertNull(
            $this->lock()->acquire('page:one'),
            'a stale holder must not be able to delete the current holder\'s lock'
        );
    }

    public function testReleasingAnUnheldLockIsHarmless(): void
    {
        $this->lock()->release('page:never-locked', 'any-token');

        self::assertIsString($this->lock()->acquire('page:never-locked'));
    }

    public function testLocksAreIndependentPerKey(): void
    {
        self::assertIsString($this->lock()->acquire('page:one'));
        self::assertIsString($this->lock()->acquire('page:two'));
    }

    public function testAnExpiredLockCanBeAcquiredAgain(): void
    {
        self::assertIsString($this->lock()->acquire('page:one', 1));

        sleep(2);

        self::assertIsString(
            $this->lock()->acquire('page:one'),
            'a crashed worker must not hold the lock forever'
        );
    }

    public function testTheSameTokenCannotBeReusedAfterRelease(): void
    {
        $lock = $this->lock();
        $first = $lock->acquire('page:one');

        self::assertIsString($first);
        $lock->release('page:one', $first);

        $second = $this->lock()->acquire('page:one');

        self::assertIsString($second);
        self::assertNotSame($first, $second, 'each acquisition gets its own token');
    }
}
