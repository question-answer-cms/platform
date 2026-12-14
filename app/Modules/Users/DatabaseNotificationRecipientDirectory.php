<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The users-table adapter for notification recipients.
 */
final class DatabaseNotificationRecipientDirectory implements NotificationRecipientDirectory
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function find(string $userId): ?NotificationRecipient
    {
        $row = $this->connection->fetchOne(
            'SELECT id, email, display_name, locale, status FROM users WHERE id = ?',
            [$userId]
        );

        if ($row === null || ($row['status'] ?? null) !== 'active') {
            return null;
        }

        return new NotificationRecipient(
            userId: (string) $row['id'],
            email: (string) $row['email'],
            name: (string) $row['display_name'],
            locale: (string) $row['locale'],
        );
    }
}
