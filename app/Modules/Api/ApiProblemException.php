<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use RuntimeException;

/**
 * Exception carrying an RFC 9457 ProblemDocument for API error handling (API-002).
 */
final class ApiProblemException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly ProblemDocument $problem,
        public readonly array $headers = [],
    ) {
        parent::__construct($problem->detail, $problem->status);
    }
}
