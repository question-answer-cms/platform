<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use RuntimeException;

/**
 * Thrown when an extension manifest or discovery operation is refused (EXT-001).
 */
final class ManifestRejected extends RuntimeException
{
    public const REASON_INVALID_JSON = 'invalid_json';
    public const REASON_SCHEMA_VIOLATION = 'schema_violation';
    public const REASON_LANGUAGE_PACK_ENTRYPOINT = 'language_pack_entrypoint';
    public const REASON_MISSING_ENTRYPOINT = 'missing_entrypoint';
    public const REASON_INCOMPATIBLE_CORE = 'incompatible_core';
    public const REASON_INCOMPATIBLE_PHP = 'incompatible_php';
    public const REASON_DUPLICATE_ID = 'duplicate_id';
    public const REASON_INVALID_DIRECTORY = 'invalid_directory';
    public const REASON_SYMLINK_ESCAPE = 'symlink_escape';
    public const REASON_REQUEST_TIME_FORBIDDEN = 'request_time_forbidden';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Extension manifest rejected (%s): %s', $reasonCode, $detail));
    }
}
