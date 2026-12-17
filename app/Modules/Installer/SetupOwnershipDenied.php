<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Fail-closed denial raised when browser installer ownership proof or session lock fails (INS-002).
 */
final class SetupOwnershipDenied extends RuntimeException
{
    public const REASON_MISSING_TOKEN = 'missing_token';
    public const REASON_WRONG_TOKEN = 'wrong_token';
    public const REASON_EXPIRED_TOKEN = 'expired_token';
    public const REASON_REUSED_TOKEN = 'reused_token';
    public const REASON_SESSION_LOCKED = 'session_locked';
    public const REASON_SESSION_EXPIRED = 'session_expired';
    public const REASON_INVALID_SESSION = 'invalid_session';

    public function __construct(
        public readonly string $reason,
        public readonly int $httpStatus,
        string $message,
    ) {
        parent::__construct($message, $httpStatus);
    }
}
