<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use InvalidArgumentException;

/**
 * Immutable result of a single subsystem health probe (INS-005).
 */
final readonly class HealthCheckResult
{
    public function __construct(
        public string $name,
        public bool $healthy,
        public string $detail = '',
    ) {
        if (trim($this->name) === '') {
            throw new InvalidArgumentException('Health check name must not be empty.');
        }
    }
}
