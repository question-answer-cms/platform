<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * CSRF tokens in their own table.
 *
 * The `sessions` table has no payload column, and adding one would put a per-request write on the
 * hottest row in the application. A small table keyed by the session is the smaller change and the
 * cheaper one: a token is written once per session, not once per request.
 */
final class DatabaseCsrfTokenStore implements CsrfTokenStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function find(string $sessionId, string $purpose): ?string
    {
        $row = $this->connection->fetchOne(
            'SELECT token FROM csrf_tokens WHERE session_id = ? AND purpose = ?',
            [$sessionId, $purpose]
        );

        return isset($row['token']) && is_string($row['token']) ? $row['token'] : null;
    }

    public function save(string $sessionId, string $purpose, string $token): void
    {
        $this->connection->execute(
            'INSERT INTO csrf_tokens (session_id, purpose, token, created_at) VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE token = VALUES(token), created_at = VALUES(created_at)',
            [$sessionId, $purpose, $token, gmdate('Y-m-d H:i:s')]
        );
    }

    public function forget(string $sessionId): void
    {
        $this->connection->execute('DELETE FROM csrf_tokens WHERE session_id = ?', [$sessionId]);
    }
}
