<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Flag recorded whenever an unverifiable, fabricated, external, or non-public citation
 * is stripped from an AI-generated draft (AI-004).
 */
final readonly class RemovedCitationFlag
{
    public const REASON_NOT_FOUND = 'not_found';
    public const REASON_NOT_PUBLIC = 'not_public';
    public const REASON_NOT_RETRIEVED = 'not_retrieved';
    public const REASON_EXTERNAL_URL = 'external_url';

    public const ALLOWED_REASONS = [
        self::REASON_NOT_FOUND,
        self::REASON_NOT_PUBLIC,
        self::REASON_NOT_RETRIEVED,
        self::REASON_EXTERNAL_URL,
    ];

    public function __construct(
        public string $citedId,
        public string $reason,
    ) {
        if (trim($this->citedId) === '') {
            throw new InvalidArgumentException('Removed citation flag requires a non-empty citedId.');
        }

        if (!in_array($this->reason, self::ALLOWED_REASONS, true)) {
            throw new InvalidArgumentException(sprintf('Invalid removed citation reason "%s".', $this->reason));
        }
    }
}
