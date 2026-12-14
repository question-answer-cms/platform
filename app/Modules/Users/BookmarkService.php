<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;

/**
 * Bookmarking a question.
 *
 * A bookmark is a **follow**, not a private save: it is what makes the user a recipient of answer
 * notifications. That is why a bookmark is only allowed on publicly visible content — following
 * something hidden would either leak its existence through the notification or notify about a page
 * the user cannot open.
 */
final class BookmarkService
{
    public function __construct(
        private readonly NotificationStore $store,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @throws NotificationRejected
     */
    public function bookmark(Actor $actor, string $questionId): void
    {
        $this->authorizer->authorize($actor, 'bookmark.create', 'content');

        $userId = $this->requireUser($actor);

        if (!$this->store->isPubliclyVisible($questionId)) {
            throw NotificationRejected::because('you can only bookmark publicly visible questions');
        }

        $this->store->bookmark($userId, $questionId);
    }

    /**
     * @throws NotificationRejected
     */
    public function unbookmark(Actor $actor, string $questionId): void
    {
        $this->authorizer->authorize($actor, 'bookmark.delete', 'content');

        $this->store->unbookmark($this->requireUser($actor), $questionId);
    }

    /**
     * @return list<string>
     */
    public function bookmarks(string $userId): array
    {
        return $this->store->bookmarks($userId);
    }

    /**
     * @throws NotificationRejected
     */
    private function requireUser(Actor $actor): string
    {
        if ($actor->userId === null || $actor->userId === '') {
            throw NotificationRejected::because('an anonymous actor cannot bookmark');
        }

        return $actor->userId;
    }
}
