<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Users;

use QuestionAnswer\Contracts\Security\PasswordHasher;

/**
 * A password hasher that records what it was asked to do.
 *
 * Used where the test is about the *service's* behaviour — enumeration equalisation, rehash on
 * login — rather than about Argon2id, which has its own tests against the real implementation.
 */
final class RecordingPasswordHasher implements PasswordHasher
{
    public int $hashCalls = 0;

    public int $verifyCalls = 0;

    /**
     * @param array<string, string> $hashes Plaintext to stored hash.
     */
    public function __construct(
        private array $hashes = [],
        private bool $needsRehash = false,
    ) {
    }

    public function hash(string $plainPassword): string
    {
        $this->hashCalls++;

        return 'hashed:' . $plainPassword . ':' . $this->hashCalls;
    }

    public function verify(string $plainPassword, string $storedHash): bool
    {
        $this->verifyCalls++;

        return ($this->hashes[$plainPassword] ?? null) === $storedHash;
    }

    public function needsRehash(string $storedHash): bool
    {
        return $this->needsRehash;
    }
}
