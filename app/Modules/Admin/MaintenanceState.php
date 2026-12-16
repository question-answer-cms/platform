<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable maintenance mode state (ADMIN-006).
 */
final readonly class MaintenanceState
{
    public function __construct(
        public bool $enabled,
        public int $retryAfterSeconds = 300,
        public string $message = 'Scheduled maintenance in progress.',
        public ?int $updatedAt = null,
        public ?string $updatedBy = null,
    ) {
    }
}
