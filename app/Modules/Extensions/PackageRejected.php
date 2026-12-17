<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use RuntimeException;

/**
 * Thrown when extension package verification or extraction fails closed (EXT-006).
 */
final class PackageRejected extends RuntimeException
{
    public const REASON_MISSING_ARCHIVE = 'missing_archive';
    public const REASON_INVALID_ARCHIVE = 'invalid_archive';
    public const REASON_MISSING_SIGNATURE = 'missing_signature';
    public const REASON_UNTRUSTED_KEY = 'untrusted_key';
    public const REASON_INVALID_SIGNATURE = 'invalid_signature';
    public const REASON_ADMIN_STEP_UP_REQUIRED = 'admin_step_up_required';
    public const REASON_TRAVERSAL_ENTRY = 'traversal_entry';
    public const REASON_ARCHIVE_LIMIT_EXCEEDED = 'archive_limit_exceeded';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Extension package rejected (%s): %s', $reasonCode, $detail));
    }
}
