<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Security\RateLimiter;

/**
 * The brute-force policy: what is limited, how hard, and per what.
 *
 * Three buckets, because they defend against different attackers:
 *
 * - **per account** — 5 attempts per 15 minutes stops a password guesser targeting one person;
 * - **per IP** — 20 attempts per 15 minutes stops one host spraying many accounts, and is generous
 *   enough that a shared office NAT does not lock itself out immediately;
 * - **per token** — for API callers, where there is no session to attribute the request to.
 *
 * Per-account is checked first and reported first. An attacker who is throttled by account but not
 * by IP learns nothing about the account's existence, because the refusal is the same for any
 * address: a throttled account and a random one both return "too many attempts".
 */
final class LoginThrottle
{
    public const ACCOUNT_MAX = 5;

    public const ACCOUNT_WINDOW = 900;

    public const IP_MAX = 20;

    public const IP_WINDOW = 900;

    public const MFA_MAX = 10;

    public const MFA_WINDOW = 900;

    public const TOKEN_MAX = 120;

    public const TOKEN_WINDOW = 60;

    public const MAIL_MAX = 20;

    public const MAIL_WINDOW = 3600;

    public function __construct(
        private readonly RateLimiter $limiter,
    ) {
    }

    /**
     * @return array{allowed: bool, retryAfterSeconds: int}
     */
    public function attempt(string $email, string $ip): array
    {
        return $this->strictest([
            $this->limiter->hit('login:account:' . mb_strtolower(trim($email)), self::ACCOUNT_MAX, self::ACCOUNT_WINDOW),
            $this->limiter->hit('login:ip:' . $ip, self::IP_MAX, self::IP_WINDOW),
        ]);
    }

    /**
     * @return array{allowed: bool, retryAfterSeconds: int}
     */
    public function attemptMfa(string $userId, string $ip): array
    {
        return $this->strictest([
            $this->limiter->hit('mfa:account:' . $userId, self::MFA_MAX, self::MFA_WINDOW),
            $this->limiter->hit('login:ip:' . $ip, self::IP_MAX, self::IP_WINDOW),
        ]);
    }

    /**
     * @return array{allowed: bool, retryAfterSeconds: int}
     */
    public function attemptToken(string $tokenId): array
    {
        $result = $this->limiter->hit('api:token:' . $tokenId, self::TOKEN_MAX, self::TOKEN_WINDOW);

        return ['allowed' => $result['allowed'], 'retryAfterSeconds' => $result['retryAfterSeconds']];
    }

    /**
     * Mail is limited per recipient: a compromised account that tries to send a thousand messages
     * to one address is the case worth stopping, and a per-sender limit would also throttle a
     * legitimate newsletter.
     *
     * @return array{allowed: bool, retryAfterSeconds: int}
     */
    public function attemptMail(string $recipient): array
    {
        $result = $this->limiter->hit('mail:recipient:' . mb_strtolower(trim($recipient)), self::MAIL_MAX, self::MAIL_WINDOW);

        return ['allowed' => $result['allowed'], 'retryAfterSeconds' => $result['retryAfterSeconds']];
    }

    /**
     * A successful login clears the account bucket for that address, so a person who mistyped four
     * times is not throttled for the next quarter of an hour.
     */
    public function resetAfterSuccess(string $email): void
    {
        $this->limiter->reset('login:account:' . mb_strtolower(trim($email)));
    }

    /**
     * @param list<array{allowed: bool, remaining: int, retryAfterSeconds: int}> $results
     *
     * @return array{allowed: bool, retryAfterSeconds: int}
     */
    private function strictest(array $results): array
    {
        $allowed = true;
        $retryAfter = 0;

        foreach ($results as $result) {
            if (!$result['allowed']) {
                $allowed = false;
                $retryAfter = max($retryAfter, $result['retryAfterSeconds']);
            }
        }

        return ['allowed' => $allowed, 'retryAfterSeconds' => $retryAfter];
    }
}
