<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Summary of a bulk content moderation operation (ADMIN-002).
 */
final readonly class BulkModerationResult
{
    /**
     * @param list<string> $affectedIds
     * @param list<string> $skippedIds
     */
    public function __construct(
        public string $action,
        public array $affectedIds,
        public array $skippedIds,
    ) {
    }
}
