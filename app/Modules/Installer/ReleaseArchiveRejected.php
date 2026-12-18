<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use RuntimeException;

/**
 * Thrown when a release archive fails downgrade, size, hash, traversal, or link checks (UPD-002, SEC-G-02, SEC-G-03).
 */
final class ReleaseArchiveRejected extends RuntimeException
{
    public const REASON_DOWNGRADE_REFUSED = 'downgrade_refused';
    public const REASON_SIZE_MISMATCH = 'size_mismatch';
    public const REASON_HASH_MISMATCH = 'hash_mismatch';
    public const REASON_INVALID_ARCHIVE = 'invalid_archive';
    public const REASON_PATH_TRAVERSAL = 'path_traversal';
    public const REASON_LINK_FORBIDDEN = 'link_forbidden';
    public const REASON_STAGING_FAILED = 'staging_failed';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Release archive rejected (%s): %s', $reasonCode, $detail));
    }
}
