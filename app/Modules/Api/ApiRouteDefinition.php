<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * Immutable descriptor for a versioned /api/v1 route (API-001).
 */
final readonly class ApiRouteDefinition
{
    public function __construct(
        public string $method,
        public string $path,
        public string $operationId,
        public string $summary,
        public string $requiredScope,
        public string $tag,
    ) {
    }
}
