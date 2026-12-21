<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Server-side visibility lookup result for a candidate citation ID (AI-004).
 */
final readonly class AiCitationLookupResult
{
    public const STATUS_PUBLIC = 'public';
    public const STATUS_PRIVATE = 'private';
    public const STATUS_NOT_FOUND = 'not_found';

    private function __construct(
        public string $status,
        public ?AiCitation $citation,
    ) {
        if ($this->status === self::STATUS_PUBLIC && $this->citation === null) {
            throw new InvalidArgumentException('Public citation lookup result must carry an AiCitation.');
        }
    }

    public static function foundPublic(AiCitation $citation): self
    {
        return new self(self::STATUS_PUBLIC, $citation);
    }

    public static function foundPrivate(): self
    {
        return new self(self::STATUS_PRIVATE, null);
    }

    public static function notFound(): self
    {
        return new self(self::STATUS_NOT_FOUND, null);
    }
}
