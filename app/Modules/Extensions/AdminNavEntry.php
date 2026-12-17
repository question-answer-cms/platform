<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Immutable admin navigation entry contributed by an extension (EXT-004).
 */
final readonly class AdminNavEntry
{
    public function __construct(
        public string $extensionId,
        public string $id,
        public string $label,
        public string $href,
        public int $priority = 0,
        public string $requiredRole = 'admin',
    ) {
    }
}
