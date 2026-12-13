<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use RuntimeException;

/**
 * An SMTP conversation failed.
 *
 * The message never contains a credential: a failure is logged and often shown to an administrator,
 * and an AUTH exchange is exactly the moment when a password is in scope.
 */
final class SmtpFailure extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The SMTP conversation failed: ' . $reason);
    }
}
