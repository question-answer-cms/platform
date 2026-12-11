<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\PasswordHasher;

/**
 * Argon2id password hashing, with bcrypt as a reported fallback.
 *
 * Argon2id is the default because it is memory-hard: a GPU or ASIC attack on it costs far more than
 * on bcrypt, which is the whole reason it exists. `PASSWORD_ARGON2ID` is present on a normal PHP
 * 8 build, but a host can be compiled without it, so the fallback is real rather than theoretical —
 * and it is **reported**, not hidden, because an operator should know which algorithm their
 * installation is using.
 *
 * `needsRehash()` compares against the current algorithm and cost, so a login can transparently
 * upgrade an old hash. That is the only place a password is available in plaintext, which is why
 * rehashing lives at login rather than in a background job.
 */
final class Argon2PasswordHasher implements PasswordHasher
{
    public const ARGON2ID = 'argon2id';

    public const BCRYPT = 'bcrypt';

    /**
     * @param array<string, int> $argon2Options Forwarded to password_hash when using Argon2id.
     */
    public function __construct(
        private readonly array $argon2Options = [],
        private readonly int $bcryptCost = 12,
    ) {
    }

    public function hash(string $plainPassword): string
    {
        // password_hash() is typed as non-empty-string on PHP 8 and raises ValueError on an invalid
        // option, so a false return is not a case worth guarding.
        return password_hash($plainPassword, $this->algorithm(), $this->options());
    }

    public function verify(string $plainPassword, string $storedHash): bool
    {
        return password_verify($plainPassword, $storedHash);
    }

    public function needsRehash(string $storedHash): bool
    {
        // An unrecognised algorithm is also a reason to rehash: the only correct action is to
        // replace it at the next successful login.
        return password_needs_rehash($storedHash, $this->algorithm(), $this->options());
    }

    /**
     * The algorithm new hashes use: `argon2id` when the build provides it, `bcrypt` otherwise.
     */
    public function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? self::ARGON2ID : self::BCRYPT;
    }

    public function isUsingFallback(): bool
    {
        return $this->algorithm() === self::BCRYPT;
    }

    /**
     * @return array<string, int>
     */
    private function options(): array
    {
        return $this->algorithm() === self::BCRYPT
            ? ['cost' => $this->bcryptCost]
            : $this->argon2Options;
    }
}
