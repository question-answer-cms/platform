<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Thrown when signed release metadata fails verification or compatibility checks (UPD-001, SEC-G-01).
 */
final class ReleaseMetadataRejected extends RuntimeException
{
    public const REASON_INVALID_JSON = 'invalid_json';
    public const REASON_SCHEMA_VIOLATION = 'schema_violation';
    public const REASON_UNKNOWN_KEY = 'unknown_key';
    public const REASON_REVOKED_KEY = 'revoked_key';
    public const REASON_INVALID_SIGNATURE = 'invalid_signature';
    public const REASON_EXPIRED_METADATA = 'expired_metadata';
    public const REASON_INCOMPATIBLE_CORE = 'incompatible_core';
    public const REASON_INCOMPATIBLE_PHP = 'incompatible_php';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Release metadata rejected (%s): %s', $reasonCode, $detail));
    }
}
