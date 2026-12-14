<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for bookmarks, notifications and preferences.
 */
final class DatabaseNotificationStore implements NotificationStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function bookmark(string $userId, string $questionId): void
    {
        $this->connection->execute(
            'INSERT INTO bookmarks (user_id, question_id, created_at) VALUES (?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE question_id = question_id',
            [$userId, $questionId, $this->now()]
        );
    }

    public function unbookmark(string $userId, string $questionId): void
    {
        $this->connection->execute(
            'DELETE FROM bookmarks WHERE user_id = ? AND question_id = ?',
            [$userId, $questionId]
        );
    }

    public function bookmarks(string $userId): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT b.question_id FROM bookmarks b '
            . "INNER JOIN content_nodes cn ON cn.id = b.question_id "
            . "WHERE b.user_id = ? AND cn.status = 'published' AND cn.visibility = 'public' AND cn.deleted_at IS NULL "
            . 'ORDER BY b.created_at DESC, b.question_id DESC',
            [$userId]
        );

        return array_map(static fn (array $row): string => (string) $row['question_id'], $rows);
    }

    public function bookmarkersOf(string $questionId, ?string $exceptUserId = null): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT user_id FROM bookmarks WHERE question_id = ?' . ($exceptUserId === null ? '' : ' AND user_id <> ?'),
            $exceptUserId === null ? [$questionId] : [$questionId, $exceptUserId]
        );

        return array_map(static fn (array $row): string => (string) $row['user_id'], $rows);
    }

    public function insert(string $userId, string $type, string $nodeId, ?string $actorId): string
    {
        $id = (string) random_int(1, 2 ** 62);

        $this->connection->execute(
            'INSERT INTO notifications (id, user_id, type, node_id, actor_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $userId, $type, $nodeId, $actorId, $this->now()]
        );

        return $id;
    }

    public function inbox(string $userId, int $limit = 50): array
    {
        $limit = max(1, min($limit, 100));

        $rows = $this->connection->fetchAll(
            'SELECT n.id, n.type, n.node_id, n.actor_id, n.created_at, n.read_at FROM notifications n '
            . 'INNER JOIN content_nodes cn ON cn.id = n.node_id '
            . "WHERE n.user_id = ? AND cn.status = 'published' AND cn.visibility = 'public' AND cn.deleted_at IS NULL "
            . 'ORDER BY n.created_at DESC, n.id DESC LIMIT ' . $limit,
            [$userId]
        );

        $inbox = [];

        foreach ($rows as $row) {
            $inbox[] = [
                'id' => (string) $row['id'],
                'type' => (string) $row['type'],
                'nodeId' => (string) $row['node_id'],
                'actorId' => $row['actor_id'] === null ? null : (string) $row['actor_id'],
                'createdAt' => (string) $row['created_at'],
                'readAt' => $row['read_at'] === null ? null : (string) $row['read_at'],
            ];
        }

        return $inbox;
    }

    public function markRead(string $userId, string $notificationId): bool
    {
        return $this->connection->execute(
            'UPDATE notifications SET read_at = ? WHERE id = ? AND user_id = ? AND read_at IS NULL',
            [$this->now(), $notificationId, $userId]
        ) > 0;
    }

    public function isEnabled(string $userId, string $type): bool
    {
        $row = $this->connection->fetchOne(
            'SELECT enabled FROM notification_preferences WHERE user_id = ? AND type = ?',
            [$userId, $type]
        );

        // No row means the default, which is enabled: an opt-out is an explicit choice.
        return $row === null || (int) $row['enabled'] === 1;
    }

    public function setEnabled(string $userId, string $type, bool $enabled): void
    {
        $this->connection->execute(
            'INSERT INTO notification_preferences (user_id, type, enabled, updated_at) VALUES (?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = VALUES(updated_at)',
            [$userId, $type, $enabled ? 1 : 0, $this->now()]
        );
    }

    public function nodeVisibility(string $nodeId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT status, visibility, author_id FROM content_nodes WHERE id = ?',
            [$nodeId]
        );

        if ($row === null) {
            return null;
        }

        return [
            'status' => (string) $row['status'],
            'visibility' => (string) $row['visibility'],
            'authorId' => (string) $row['author_id'],
        ];
    }

    public function isPubliclyVisible(string $nodeId): bool
    {
        $row = $this->connection->fetchOne(
            "SELECT COUNT(*) AS matches FROM content_nodes WHERE id = ? AND status = 'published' AND visibility = 'public' AND deleted_at IS NULL",
            [$nodeId]
        );

        return (int) ($row['matches'] ?? 0) > 0;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
