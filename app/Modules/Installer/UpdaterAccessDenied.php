<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Thrown when an unauthenticated, non-admin, or non-step-up caller accesses updater actions (UPD-006).
 */
final class UpdaterAccessDenied extends RuntimeException
{
    public const REASON_UNAUTHENTICATED = 'unauthenticated';
    public const REASON_NOT_ADMIN = 'not_admin';
    public const REASON_STEP_UP_REQUIRED = 'step_up_required';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Updater access denied (%s): %s', $reasonCode, $detail));
    }
}
