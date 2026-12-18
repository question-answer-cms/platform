<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Thrown when creating, verifying, or restoring an update backup fails (UPD-003).
 */
final class BackupException extends RuntimeException
{
    public const REASON_INVALID_PATH = 'invalid_path';
    public const REASON_INCOMPLETE_BACKUP = 'incomplete_backup';
    public const REASON_CORRUPT_BACKUP = 'corrupt_backup';
    public const REASON_IO_ERROR = 'io_error';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Update backup failed (%s): %s', $reasonCode, $detail));
    }
}
