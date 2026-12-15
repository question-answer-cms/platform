<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use RuntimeException;

/**
 * A privacy request that breaks a rule.
 */
final class PrivacyRejected extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The privacy request was rejected: ' . $reason . '.');
    }
}
