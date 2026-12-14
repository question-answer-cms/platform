<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Users;

use QuestionAnswer\Modules\Users\NotificationStore;

/**
 * In-memory notifications, bookmarks and preferences.
 */
final class InMemoryNotificationStore implements NotificationStore
{
    /**
     * @var array<string, list<string>>
     */
    private array $bookmarks = [];

    /**
     * @var list<array{id: string, userId: string, type: string, nodeId: string, actorId: string|null, createdAt: string, readAt: string|null}>
     */
    private array $notifications = [];

    /**
     * @var array<string, bool>
     */
    private array $preferences = [];

    /**
     * @var array<string, bool>
     */
    public array $visible = [];

    /**
     * @var array<string, string>
     */
    public array $authors = [];

    private int $nextId = 1;

    public function bookmark(string $userId, string $questionId): void
    {
        if (!in_array($questionId, $this->bookmarks[$userId] ?? [], true)) {
            $this->bookmarks[$userId][] = $questionId;
        }
    }

    public function unbookmark(string $userId, string $questionId): void
    {
        $this->bookmarks[$userId] = array_values(array_filter(
            $this->bookmarks[$userId] ?? [],
            static fn (string $id): bool => $id !== $questionId
        ));
    }

    public function bookmarks(string $userId): array
    {
        return array_values(array_filter(
            $this->bookmarks[$userId] ?? [],
            fn (string $id): bool => $this->visible[$id] ?? false
        ));
    }

    public function bookmarkersOf(string $questionId, ?string $exceptUserId = null): array
    {
        $users = [];

        foreach ($this->bookmarks as $userId => $questions) {
            if (in_array($questionId, $questions, true) && $userId !== $exceptUserId) {
                $users[] = (string) $userId;
            }
        }

        return $users;
    }

    public function insert(string $userId, string $type, string $nodeId, ?string $actorId): string
    {
        $id = 'n' . $this->nextId++;
        $this->notifications[] = [
            'id' => $id,
            'userId' => $userId,
            'type' => $type,
            'nodeId' => $nodeId,
            'actorId' => $actorId,
            'createdAt' => gmdate('Y-m-d H:i:s'),
            'readAt' => null,
        ];

        return $id;
    }

    public function inbox(string $userId, int $limit = 50): array
    {
        $out = [];

        foreach (array_reverse($this->notifications) as $notification) {
            if ($notification['userId'] !== $userId) {
                continue;
            }

            if (!($this->visible[$notification['nodeId']] ?? false)) {
                continue;
            }

            $out[] = [
                'id' => $notification['id'],
                'type' => $notification['type'],
                'nodeId' => $notification['nodeId'],
                'actorId' => $notification['actorId'],
                'createdAt' => $notification['createdAt'],
                'readAt' => $notification['readAt'],
            ];

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function markRead(string $userId, string $notificationId): bool
    {
        foreach ($this->notifications as $index => $notification) {
            if ($notification['id'] === $notificationId && $notification['userId'] === $userId && $notification['readAt'] === null) {
                $this->notifications[$index]['readAt'] = gmdate('Y-m-d H:i:s');

                return true;
            }
        }

        return false;
    }

    public function isEnabled(string $userId, string $type): bool
    {
        return $this->preferences[$userId . '|' . $type] ?? true;
    }

    public function setEnabled(string $userId, string $type, bool $enabled): void
    {
        $this->preferences[$userId . '|' . $type] = $enabled;
    }

    public function nodeVisibility(string $nodeId): ?array
    {
        if (!isset($this->visible[$nodeId])) {
            return null;
        }

        return [
            'status' => 'published',
            'visibility' => $this->visible[$nodeId] ? 'public' : 'private',
            'authorId' => $this->authors[$nodeId] ?? '0',
        ];
    }

    public function isPubliclyVisible(string $nodeId): bool
    {
        return $this->visible[$nodeId] ?? false;
    }

    /**
     * @return list<array{id: string, userId: string, type: string, nodeId: string, actorId: string|null, createdAt: string, readAt: string|null}>
     */
    public function all(): array
    {
        return $this->notifications;
    }
}
