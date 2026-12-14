<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * Persistence for bookmarks, notifications and preferences.
 *
 * Every read that could expose a notification or a bookmark joins `content_nodes` and filters to
 * published, public content: a notification about something that has since been hidden must not be
 * served, and the store is where that decision can be made once for every caller.
 */
interface NotificationStore
{
    public function bookmark(string $userId, string $questionId): void;

    public function unbookmark(string $userId, string $questionId): void;

    /**
     * @return list<string> Publicly visible questions the user bookmarked.
     */
    public function bookmarks(string $userId): array;

    /**
     * @return list<string> Users who bookmarked the question, excluding the given actor.
     */
    public function bookmarkersOf(string $questionId, ?string $exceptUserId = null): array;

    public function insert(string $userId, string $type, string $nodeId, ?string $actorId): string;

    /**
     * @return list<array{id: string, type: string, nodeId: string, actorId: string|null, createdAt: string, readAt: string|null}>
     */
    public function inbox(string $userId, int $limit = 50): array;

    public function markRead(string $userId, string $notificationId): bool;

    public function isEnabled(string $userId, string $type): bool;

    public function setEnabled(string $userId, string $type, bool $enabled): void;

    /**
     * @return array{status: string, visibility: string, authorId: string}|null
     */
    public function nodeVisibility(string $nodeId): ?array;

    public function isPubliclyVisible(string $nodeId): bool;
}
