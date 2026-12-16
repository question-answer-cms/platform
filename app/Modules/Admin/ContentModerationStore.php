<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Persistence boundary for admin content and moderation operations (ADMIN-002).
 */
interface ContentModerationStore
{
    public function findById(string $id): ?ModerationContentItem;

    /**
     * @return list<ModerationContentItem>
     */
    public function list(ContentFilter $filter): array;

    public function updateContent(
        string $id,
        string $title,
        string $body,
        int $updatedAt,
    ): ModerationContentItem;

    public function setVisibility(
        string $id,
        Visibility $visibility,
        int $updatedAt,
    ): ModerationContentItem;

    /**
     * Execute a moderation mutation atomically.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transactional(callable $callback): mixed;
}
