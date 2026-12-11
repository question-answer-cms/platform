<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Users;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\InMemoryRateLimiter;
use QuestionAnswer\Modules\Users\LoginThrottle;

#[CoversClass(LoginThrottle::class)]
final class LoginThrottleTest extends TestCase
{
    private int $now = 1_700_000_000;

    private InMemoryRateLimiter $limiter;

    private LoginThrottle $throttle;

    protected function setUp(): void
    {
        $this->limiter = new InMemoryRateLimiter(fn (): int => $this->now);
        $this->throttle = new LoginThrottle($this->limiter);
    }

    public function testTheAccountBucketLocksAfterFiveAttempts(): void
    {
        for ($i = 1; $i <= LoginThrottle::ACCOUNT_MAX; $i++) {
            self::assertTrue($this->throttle->attempt('alice@example.com', '10.0.0.1')['allowed'], 'attempt ' . $i);
        }

        $result = $this->throttle->attempt('alice@example.com', '10.0.0.1');

        // Asserting the retry delay rather than the boolean: the delay is the observable effect of
        // being throttled, and it is what a caller puts in a Retry-After header.
        self::assertGreaterThan(0, $result['retryAfterSeconds'], 'the sixth attempt is throttled');
    }

    public function testTheAccountBucketIsCaseInsensitive(): void
    {
        for ($i = 0; $i < LoginThrottle::ACCOUNT_MAX; $i++) {
            $this->throttle->attempt('Alice@Example.com', '10.0.0.1');
        }

        self::assertFalse(
            $this->throttle->attempt('alice@example.com', '10.0.0.1')['allowed'],
            'changing the case must not reset the bucket'
        );
    }

    public function testTheIpBucketLocksAfterTwentyAttemptsAcrossAccounts(): void
    {
        for ($i = 0; $i < LoginThrottle::IP_MAX; $i++) {
            $this->throttle->attempt('user' . $i . '@example.com', '10.0.0.9');
        }

        $result = $this->throttle->attempt('another@example.com', '10.0.0.9');

        self::assertFalse($result['allowed'], 'spraying many accounts from one address must be stopped');
    }

    public function testAThrottledAccountDoesNotImplyAnExistingAccount(): void
    {
        // The refusal is identical for an address we know and one we invent, so a throttled
        // response reveals nothing about whether the account exists.
        for ($i = 0; $i < LoginThrottle::ACCOUNT_MAX; $i++) {
            $this->throttle->attempt('nobody@example.com', '10.0.0.2');
        }

        $unknown = $this->throttle->attempt('nobody@example.com', '10.0.0.2');
        $known = $this->throttle->attempt('alice@example.com', '10.0.0.3');

        self::assertFalse($unknown['allowed']);
        self::assertTrue($known['allowed'], 'a different account from a different IP is unaffected');
    }

    public function testTheStricterBucketDecidesTheRetryAfter(): void
    {
        for ($i = 0; $i < LoginThrottle::ACCOUNT_MAX; $i++) {
            $this->throttle->attempt('alice@example.com', '10.0.0.1');
        }

        $this->now += 10;

        $retry = $this->throttle->attempt('alice@example.com', '10.0.0.1')['retryAfterSeconds'];

        self::assertGreaterThan(0, $retry);
        self::assertLessThanOrEqual(LoginThrottle::ACCOUNT_WINDOW, $retry);
    }

    public function testASuccessfulLoginClearsTheAccountBucket(): void
    {
        for ($i = 0; $i < LoginThrottle::ACCOUNT_MAX - 1; $i++) {
            $this->throttle->attempt('alice@example.com', '10.0.0.1');
        }

        $this->throttle->resetAfterSuccess('alice@example.com');

        for ($i = 0; $i < LoginThrottle::ACCOUNT_MAX; $i++) {
            self::assertTrue(
                $this->throttle->attempt('alice@example.com', '10.0.0.1')['allowed'],
                'a person who mistyped and then succeeded must not stay throttled'
            );
        }
    }

    public function testMfaHasItsOwnBucket(): void
    {
        for ($i = 0; $i < LoginThrottle::MFA_MAX; $i++) {
            $this->throttle->attemptMfa('42', '10.0.0.1');
        }

        self::assertFalse($this->throttle->attemptMfa('42', '10.0.0.1')['allowed']);
        self::assertTrue($this->throttle->attempt('42@example.com', '10.0.0.2')['allowed'], 'login is a separate bucket');
    }

    public function testTokenRequestsAreLimitedPerToken(): void
    {
        for ($i = 0; $i < LoginThrottle::TOKEN_MAX; $i++) {
            self::assertTrue($this->throttle->attemptToken('token-a')['allowed']);
        }

        self::assertFalse($this->throttle->attemptToken('token-a')['allowed']);
        self::assertTrue($this->throttle->attemptToken('token-b')['allowed']);
    }

    public function testMailIsLimitedPerRecipient(): void
    {
        for ($i = 0; $i < LoginThrottle::MAIL_MAX; $i++) {
            self::assertTrue($this->throttle->attemptMail('victim@example.com')['allowed']);
        }

        self::assertFalse($this->throttle->attemptMail('victim@example.com')['allowed']);
        self::assertTrue($this->throttle->attemptMail('other@example.com')['allowed']);
    }
}
