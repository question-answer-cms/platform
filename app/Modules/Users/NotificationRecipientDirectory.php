<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

/**
 * Where the recipient's address and locale come from.
 */
interface NotificationRecipientDirectory
{
    public function find(string $userId): ?NotificationRecipient;
}
