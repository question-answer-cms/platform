<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;
use Throwable;

/**
 * Raised when an installation step fails while leaving a resumable journal state (INS-003).
 */
final class InstallStepFailed extends RuntimeException
{
    public const STEP_DB_CONNECT = 'db_connect';
    public const STEP_MIGRATIONS = 'migrations';
    public const STEP_ADMIN_CREATE = 'admin_create';
    public const STEP_CONFIG_WRITE = 'config_write';

    public function __construct(
        public readonly string $step,
        string $message,
        public readonly bool $resumable = true,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
