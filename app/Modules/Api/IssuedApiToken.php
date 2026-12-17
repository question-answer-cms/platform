<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

/**
 * One-time issuance payload returning the persisted record and the unhashed bearer string (API-002).
 */
final readonly class IssuedApiToken
{
    public function __construct(
        public ApiTokenRecord $record,
        public string $plainTextToken,
    ) {
    }
}
