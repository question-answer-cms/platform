<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

/**
 * Immutable result of a single hosting feasibility or private-path check (INS-001).
 */
final readonly class PreflightCheckResult
{
    public const STATUS_PASS = 'pass';
    public const STATUS_WARN = 'warn';
    public const STATUS_FAIL = 'fail';

    public function __construct(
        public string $id,
        public string $label,
        public string $status,
        public bool $blocking,
        public string $detail,
        public ?string $remediation = null,
    ) {
    }
}
