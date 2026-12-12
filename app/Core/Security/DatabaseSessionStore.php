<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Auth\SessionStore;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * Session payloads in the `sessions` table.
 *
 * **The store enforces expiry, not the caller.** `read()` returns null for a row past either its
 * idle deadline or its absolute deadline, so a forgotten check in one controller cannot extend a
 * session indefinitely. Expired rows are deleted on read, which turns a stale session into a miss
 * and keeps the table from accumulating them.
 *
 * `regenerate()` updates the primary key in place. A delete-then-insert leaves a window in which
 * neither ID is valid, and an insert-then-delete leaves a window in which both are — a fixation
 * window either way. One statement has neither.
 */
final class DatabaseSessionStore implements SessionStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function read(string $sessionId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT id, user_id, state, device_summary, last_seen_at, idle_expires_at, absolute_expires_at, created_at '
            . 'FROM sessions WHERE id = ?',
            [$sessionId]
        );

        if ($row === null) {
            return null;
        }

        $now = time();
        $idleExpiresAt = $this->timestamp($row['idle_expires_at'] ?? null);
        $absoluteExpiresAt = $this->timestamp($row['absolute_expires_at'] ?? null);

        if (
            ($idleExpiresAt !== null && $idleExpiresAt <= $now)
            || ($absoluteExpiresAt !== null && $absoluteExpiresAt <= $now)
        ) {
            $this->destroy($sessionId);

            return null;
        }

        return [
            'user_id' => (string) $row['user_id'],
            'state' => (string) $row['state'],
            'device_summary' => $row['device_summary'] === null ? null : (string) $row['device_summary'],
            'last_seen_at' => $this->timestamp($row['last_seen_at'] ?? null),
            'idle_expires_at' => $idleExpiresAt,
            'absolute_expires_at' => $absoluteExpiresAt,
            'created_at' => $this->timestamp($row['created_at'] ?? null),
        ];
    }

    public function write(string $sessionId, array $payload, int $idleExpiresAt, int $absoluteExpiresAt): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->execute(
            'INSERT INTO sessions (id, user_id, state, device_summary, created_at, last_seen_at, idle_expires_at, absolute_expires_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), state = VALUES(state), '
            . 'device_summary = VALUES(device_summary), last_seen_at = VALUES(last_seen_at), '
            . 'idle_expires_at = VALUES(idle_expires_at), absolute_expires_at = VALUES(absolute_expires_at)',
            [
                $sessionId,
                (string) ($payload['user_id'] ?? ''),
                (string) ($payload['state'] ?? 'authenticated'),
                isset($payload['device_summary']) ? (string) $payload['device_summary'] : null,
                $now,
                $now,
                gmdate('Y-m-d H:i:s', $idleExpiresAt),
                gmdate('Y-m-d H:i:s', $absoluteExpiresAt),
            ]
        );
    }

    public function regenerate(string $oldSessionId): string
    {
        $newSessionId = bin2hex(random_bytes(16));

        // Renaming the primary key in one statement: there is no instant at which both IDs are
        // valid, and none at which neither is.
        $this->connection->execute(
            'UPDATE sessions SET id = ? WHERE id = ?',
            [$newSessionId, $oldSessionId]
        );

        return $newSessionId;
    }

    public function destroy(string $sessionId): void
    {
        $this->connection->execute('DELETE FROM sessions WHERE id = ?', [$sessionId]);
    }

    public function revokeForUser(string $userId, ?string $exceptSessionId = null): int
    {
        if ($exceptSessionId === null) {
            return $this->connection->execute('DELETE FROM sessions WHERE user_id = ?', [$userId]);
        }

        return $this->connection->execute(
            'DELETE FROM sessions WHERE user_id = ? AND id <> ?',
            [$userId, $exceptSessionId]
        );
    }

    private function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $parsed = strtotime($value . ' UTC');

        return $parsed === false ? null : $parsed;
    }
}
