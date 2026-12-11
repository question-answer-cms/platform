<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Security\RateLimiter;
use QuestionAnswer\Core\Security\InMemoryRateLimiter;

#[CoversClass(InMemoryRateLimiter::class)]
final class InMemoryRateLimiterTest extends TestCase
{
    private int $now = 1_700_000_000;

    private function limiter(): InMemoryRateLimiter
    {
        return new InMemoryRateLimiter(fn (): int => $this->now);
    }

    public function testTheContractIsImplemented(): void
    {
        self::assertInstanceOf(RateLimiter::class, $this->limiter());
    }

    public function testHitsAreAllowedUpToTheLimit(): void
    {
        $limiter = $this->limiter();

        for ($i = 1; $i <= 5; $i++) {
            $result = $limiter->hit('login:account:alice', 5, 60);

            self::assertTrue($result['allowed'], 'hit ' . $i . ' must be allowed');
            self::assertSame(5 - $i, $result['remaining']);
            self::assertSame(0, $result['retryAfterSeconds']);
        }
    }

    public function testTheLimitHoldsOnTheNextHit(): void
    {
        $limiter = $this->limiter();

        for ($i = 0; $i < 5; $i++) {
            $limiter->hit('login:account:alice', 5, 60);
        }

        $result = $limiter->hit('login:account:alice', 5, 60);

        self::assertFalse($result['allowed']);
        self::assertSame(0, $result['remaining']);
        self::assertGreaterThan(0, $result['retryAfterSeconds']);
    }

    public function testAWindowRolloverAllowsAgain(): void
    {
        $limiter = $this->limiter();

        for ($i = 0; $i < 5; $i++) {
            $limiter->hit('k', 5, 60);
        }

        self::assertFalse($limiter->hit('k', 5, 60)['allowed']);

        $this->now += 61;

        self::assertTrue($limiter->hit('k', 5, 60)['allowed'], 'a new window starts fresh');
    }

    public function testTheRetryAfterCountsToTheEndOfTheWindow(): void
    {
        $limiter = $this->limiter();

        // Align the clock to the start of a window, so the arithmetic is predictable.
        $this->now = 1_700_000_040;

        for ($i = 0; $i < 3; $i++) {
            $limiter->hit('k', 3, 60);
        }

        $this->now += 10;

        self::assertSame(50, $limiter->hit('k', 3, 60)['retryAfterSeconds']);
    }

    public function testKeysAreIsolated(): void
    {
        $limiter = $this->limiter();

        for ($i = 0; $i < 5; $i++) {
            $limiter->hit('login:account:alice', 5, 60);
        }

        self::assertFalse($limiter->hit('login:account:alice', 5, 60)['allowed']);
        self::assertTrue($limiter->hit('login:account:bob', 5, 60)['allowed'], 'one account must not throttle another');
    }

    public function testResetClearsTheBucket(): void
    {
        $limiter = $this->limiter();

        for ($i = 0; $i < 5; $i++) {
            $limiter->hit('k', 5, 60);
        }

        $limiter->reset('k');

        self::assertSame(0, $limiter->attemptsFor('k'));
        self::assertTrue($limiter->hit('k', 5, 60)['allowed']);
    }

    public function testAZeroLimitFailsClosed(): void
    {
        $result = $this->limiter()->hit('k', 0, 60);

        self::assertFalse($result['allowed'], 'a zero limit must refuse, not allow everything');
        self::assertGreaterThan(0, $result['retryAfterSeconds']);
    }

    public function testAZeroWindowFailsClosed(): void
    {
        self::assertFalse($this->limiter()->hit('k', 5, 0)['allowed']);
    }
}
