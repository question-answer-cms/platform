<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable representation of a user privacy request (export or deletion) (ADMIN-006).
 */
final readonly class PrivacyRequestRecord
{
    public function __construct(
        public string $id,
        public string $userId,
        public string $type,
        public string $status,
        public int $requestedAt,
        public ?int $handledAt = null,
        public ?string $handledBy = null,
        public ?string $artifactRef = null,
    ) {
    }
}
