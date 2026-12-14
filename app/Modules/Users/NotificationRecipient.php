<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * What a notification email needs about its recipient.
 */
final readonly class NotificationRecipient
{
    public function __construct(
        public string $userId,
        public string $email,
        public string $name,
        public string $locale,
    ) {
    }
}
