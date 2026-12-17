<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use RuntimeException;

/**
 * Thrown when an extension lifecycle transition is denied or fails safely (EXT-002).
 */
final class LifecycleRejected extends RuntimeException
{
    public const REASON_UNAUTHORIZED = 'unauthorized';
    public const REASON_STEP_UP_REQUIRED = 'step_up_required';
    public const REASON_ALREADY_INSTALLED = 'already_installed';
    public const REASON_NOT_INSTALLED = 'not_installed';
    public const REASON_ALREADY_ACTIVE = 'already_active';
    public const REASON_NOT_ACTIVE = 'not_active';
    public const REASON_MISSING_DEPENDENCY = 'missing_dependency';
    public const REASON_INCOMPATIBLE_DEPENDENCY = 'incompatible_dependency';
    public const REASON_DEPENDENCY_CYCLE = 'dependency_cycle';
    public const REASON_ACTIVE_DEPENDENTS = 'active_dependents';
    public const REASON_DOWNGRADE_FORBIDDEN = 'downgrade_forbidden';
    public const REASON_RECOMPILE_FAILED = 'recompile_failed';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function because(string $reasonCode, string $detail, ?\Throwable $previous = null): self
    {
        return new self($reasonCode, sprintf('Extension lifecycle rejected (%s): %s', $reasonCode, $detail), $previous);
    }
}
