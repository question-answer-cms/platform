<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for account tokens, over the released `tokens` table.
 *
 * `consume()` is a conditional update: two requests holding the same token race, and only one can move
 * `used_at` from null. The user id is read back afterwards, so the "already used" case needs no
 * separate lock.
 */
final class DatabaseAccountTokenStore implements AccountTokenStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function issue(string $purpose, string $userId, string $tokenHash, int $expiresAt): void
    {
        $this->connection->execute(
            'INSERT INTO tokens (id, token_hash, purpose, user_id, expires_at) VALUES (?, ?, ?, ?, ?)',
            [
                (string) random_int(1, 2 ** 62),
                $tokenHash,
                $purpose,
                $userId,
                gmdate('Y-m-d H:i:s', $expiresAt),
            ]
        );
    }

    public function consume(string $purpose, string $tokenHash): ?string
    {
        $spent = $this->connection->execute(
            'UPDATE tokens SET used_at = ? WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > ?',
            [gmdate('Y-m-d H:i:s'), $tokenHash, $purpose, gmdate('Y-m-d H:i:s')]
        );

        if ($spent === 0) {
            return null;
        }

        $row = $this->connection->fetchOne(
            'SELECT user_id FROM tokens WHERE token_hash = ? AND purpose = ?',
            [$tokenHash, $purpose]
        );

        if ($row === null || $row['user_id'] === null) {
            return null;
        }

        return (string) $row['user_id'];
    }

    public function invalidateFor(string $userId, string $purpose): void
    {
        $this->connection->execute(
            'UPDATE tokens SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL',
            [gmdate('Y-m-d H:i:s'), $userId, $purpose]
        );
    }
}
