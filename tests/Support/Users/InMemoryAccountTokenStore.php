<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Users;

use QuestionAnswer\Modules\Users\AccountTokenStore;

/**
 * In-memory account tokens with the same single-use semantics as the SQL store.
 */
final class InMemoryAccountTokenStore implements AccountTokenStore
{
    /**
     * @var array<string, array{purpose: string, userId: string, expiresAt: int, used: bool}>
     */
    private array $tokens = [];

    public function issue(string $purpose, string $userId, string $tokenHash, int $expiresAt): void
    {
        $this->tokens[$tokenHash] = [
            'purpose' => $purpose,
            'userId' => $userId,
            'expiresAt' => $expiresAt,
            'used' => false,
        ];
    }

    public function consume(string $purpose, string $tokenHash): ?string
    {
        $entry = $this->tokens[$tokenHash] ?? null;

        if ($entry === null || $entry['used'] || $entry['purpose'] !== $purpose || $entry['expiresAt'] <= time()) {
            return null;
        }

        $this->tokens[$tokenHash]['used'] = true;

        return $entry['userId'];
    }

    public function invalidateFor(string $userId, string $purpose): void
    {
        foreach ($this->tokens as $hash => $entry) {
            if ($entry['userId'] === $userId && $entry['purpose'] === $purpose && !$entry['used']) {
                $this->tokens[$hash]['used'] = true;
            }
        }
    }

    public function count(): int
    {
        return count($this->tokens);
    }
}
