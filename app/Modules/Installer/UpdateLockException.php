<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Thrown when maintenance lock acquisition/release or update journal persistence fails (UPD-004).
 */
final class UpdateLockException extends RuntimeException
{
    public const REASON_ALREADY_LOCKED = 'already_locked';
    public const REASON_INVALID_TOKEN = 'invalid_token';
    public const REASON_CORRUPT_JOURNAL = 'corrupt_journal';
    public const REASON_IO_ERROR = 'io_error';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Update lock/journal error (%s): %s', $reasonCode, $detail));
    }
}
