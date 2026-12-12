<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use RuntimeException;

/**
 * An upload was refused.
 *
 * The message is deliberately about the upload, never about how the file was detected: telling a
 * client "that is a PHP file with a .jpg name" teaches it exactly which check to defeat next.
 */
final class UploadRejected extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The file was rejected: ' . $reason . '.');
    }
}
