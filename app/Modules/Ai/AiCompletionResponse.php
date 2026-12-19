<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Immutable normalized response returned by an `AiProvider` (AI-001).
 */
final readonly class AiCompletionResponse
{
    public function __construct(
        public string $content,
        public string $providerId,
        public string $model,
        public AiUsage $usage = new AiUsage(),
        public ?string $finishReason = null,
    ) {
    }
}
