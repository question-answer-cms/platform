<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\Mailer;

/**
 * In-app notifications and optional queued email.
 *
 * Three rules:
 *
 * 1. **Visibility is checked at write and at read.** A notification is only created for content that
 *    is publicly visible, and the inbox re-checks when it lists — content can be hidden after the
 *    notification exists, and a row must not keep announcing something nobody can open.
 * 2. **Opt-out is per type and is honoured before the row exists.** A user who turned off answer
 *    notifications gets neither the row nor the email; the preference is not a display filter.
 * 3. **Email is optional and single-click unsubscribable.** The email carries RFC 8058 headers whose
 *    link is a signed token naming the recipient and the type, so one link cannot unsubscribe
 *    everything, and no server-side row is needed per email.
 */
final class NotificationService
{
    public function __construct(
        private readonly NotificationStore $store,
        private readonly NotificationRecipientDirectory $directory,
        private readonly Mailer $mailer,
        private readonly UnsubscribeToken $tokens,
        private readonly string $baseUrl,
    ) {
    }

    /**
     * Notify the question's bookmarkers that an answer was posted.
     */
    public function notifyAnswer(string $actorId, string $questionId): int
    {
        if (!$this->store->isPubliclyVisible($questionId)) {
            return 0;
        }

        return $this->notifyMany(
            NotificationType::ANSWER,
            $this->store->bookmarkersOf($questionId, $actorId),
            $questionId,
            $actorId,
            'There is a new answer to a question you bookmarked.'
        );
    }

    /**
     * Notify the author of the accepted answer.
     */
    public function notifyAccepted(string $actorId, string $questionId, string $answerAuthorId): int
    {
        if ($actorId === $answerAuthorId) {
            return 0;
        }

        if (!$this->store->isPubliclyVisible($questionId)) {
            return 0;
        }

        return $this->notifyMany(
            NotificationType::ACCEPTED,
            [$answerAuthorId],
            $questionId,
            $actorId,
            'Your answer was accepted.'
        );
    }

    /**
     * Notify a mentioned user.
     */
    public function notifyMention(string $actorId, string $nodeId, string $mentionedUserId): int
    {
        if ($actorId === $mentionedUserId) {
            return 0;
        }

        if (!$this->store->isPubliclyVisible($nodeId)) {
            return 0;
        }

        return $this->notifyMany(
            NotificationType::MENTION,
            [$mentionedUserId],
            $nodeId,
            $actorId,
            'You were mentioned in a post.'
        );
    }

    /**
     * @return list<array{id: string, type: string, nodeId: string, actorId: string|null, createdAt: string, readAt: string|null}>
     */
    public function inbox(string $userId, int $limit = 50): array
    {
        return $this->store->inbox($userId, $limit);
    }

    /**
     * @throws NotificationRejected
     */
    public function markRead(Actor $actor, string $notificationId): void
    {
        $userId = $actor->userId ?? '';

        if ($userId === '') {
            throw NotificationRejected::because('an anonymous actor has no inbox');
        }

        $this->store->markRead($userId, $notificationId);
    }

    /**
     * @throws NotificationRejected
     */
    public function setPreference(Actor $actor, string $type, bool $enabled): void
    {
        if (!in_array($type, NotificationType::ALL, true)) {
            throw NotificationRejected::because('unknown notification type');
        }

        $userId = $actor->userId ?? '';

        if ($userId === '') {
            throw NotificationRejected::because('an anonymous actor has no preferences');
        }

        $this->store->setEnabled($userId, $type, $enabled);
    }

    public function isEnabled(string $userId, string $type): bool
    {
        return $this->store->isEnabled($userId, $type);
    }

    /**
     * Apply a one-click unsubscribe token. Returns the type it disabled, or null for an invalid token.
     */
    public function unsubscribe(string $token): ?string
    {
        $parsed = $this->tokens->parse($token);

        if ($parsed === null) {
            return null;
        }

        $this->store->setEnabled($parsed['userId'], $parsed['type'], false);

        return $parsed['type'];
    }

    /**
     * @param list<string> $recipients
     */
    private function notifyMany(string $type, array $recipients, string $nodeId, string $actorId, string $message): int
    {
        $created = 0;

        foreach (array_unique($recipients) as $userId) {
            if ($userId === '' || $userId === $actorId) {
                continue;
            }

            if (!$this->store->isEnabled($userId, $type)) {
                continue;
            }

            $this->store->insert($userId, $type, $nodeId, $actorId);
            $created++;

            $recipient = $this->directory->find($userId);

            if ($recipient !== null) {
                $this->queueEmail($recipient, $type, $message, $nodeId);
            }
        }

        return $created;
    }

    private function queueEmail(NotificationRecipient $recipient, string $type, string $message, string $nodeId): void
    {
        $unsubscribe = $this->baseUrl . '/notifications/unsubscribe?token=' . $this->tokens->for($recipient->userId, $type);

        $this->mailer->queue(new EmailMessage(
            to: $recipient->email,
            subject: 'Notification: ' . $type,
            textBody: $message . "\n\nOpen: " . $this->baseUrl . '/content/' . $nodeId
                . "\n\nStop these emails: " . $unsubscribe . "\n",
            locale: $recipient->locale,
            toName: $recipient->name,
            headers: [
                'List-Unsubscribe' => '<' . $unsubscribe . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                'Auto-Submitted' => 'auto-generated',
            ],
        ));
    }
}
