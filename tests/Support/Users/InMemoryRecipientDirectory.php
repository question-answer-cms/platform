<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Users;

use QuestionAnswer\Modules\Users\NotificationRecipient;
use QuestionAnswer\Modules\Users\NotificationRecipientDirectory;

/**
 * A directory of test recipients.
 */
final class InMemoryRecipientDirectory implements NotificationRecipientDirectory
{
    /**
     * @var array<string, NotificationRecipient>
     */
    private array $recipients = [];

    public function add(string $userId, string $email, string $locale = 'en'): void
    {
        $this->recipients[$userId] = new NotificationRecipient($userId, $email, 'User ' . $userId, $locale);
    }

    public function find(string $userId): ?NotificationRecipient
    {
        return $this->recipients[$userId] ?? null;
    }
}
