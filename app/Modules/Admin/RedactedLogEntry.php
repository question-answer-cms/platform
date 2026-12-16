<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable, pre-redacted log entry for the admin log viewer (ADMIN-005, SEC-D-01).
 */
final readonly class RedactedLogEntry
{
    /**
     * @param array<string, mixed> $context Redacted structured context.
     */
    public function __construct(
        public string $timestamp,
        public string $level,
        public string $channel,
        public string $message,
        public array $context = [],
        public ?string $requestId = null,
    ) {
    }
}
