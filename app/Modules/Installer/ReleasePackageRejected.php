<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Exception raised when release ZIP packaging fails a production-readiness or
 * security exclusion invariant (INS-006).
 */
final class ReleasePackageRejected extends RuntimeException
{
    public const REASON_INVALID_PARAMETERS = 'invalid_parameters';
    public const REASON_MISSING_REQUIRED_ARTIFACT = 'missing_required_artifact';
    public const REASON_NON_AUTHORITATIVE_AUTOLOADER = 'non_authoritative_autoloader';
    public const REASON_FORBIDDEN_ENTRY = 'forbidden_entry';
    public const REASON_SYMLINK_NOT_ALLOWED = 'symlink_not_allowed';
    public const REASON_ARCHIVE_BUILD_FAILED = 'archive_build_failed';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Release package rejected [%s]: %s', $reasonCode, $detail));
    }
}
