<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use RuntimeException;

/**
 * A bookmark or notification request that breaks a rule.
 */
final class NotificationRejected extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The notification change was rejected: ' . $reason . '.');
    }
}
