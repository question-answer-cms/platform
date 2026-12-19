<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Immutable completion request passed to an `AiProvider` (AI-001).
 */
final readonly class AiCompletionRequest
{
    public const MAX_TOKENS_CEILING = 16384;

    /**
     * @param list<AiMessage> $messages
     */
    public function __construct(
        public array $messages,
        public ?string $model = null,
        public int $maxTokens = 512,
        public float $temperature = 0.2,
        public string $locale = 'en',
        public ?int $timeoutSec = null,
    ) {
        if ($this->messages === []) {
            throw new InvalidArgumentException('AI completion request requires at least one message.');
        }

        if ($this->model !== null && trim($this->model) === '') {
            throw new InvalidArgumentException('AI model override must be null or a non-empty string.');
        }

        if ($this->maxTokens < 1 || $this->maxTokens > self::MAX_TOKENS_CEILING) {
            throw new InvalidArgumentException(sprintf(
                'maxTokens must be between 1 and %d.',
                self::MAX_TOKENS_CEILING,
            ));
        }

        if ($this->temperature < 0.0 || $this->temperature > 2.0) {
            throw new InvalidArgumentException('temperature must be between 0.0 and 2.0.');
        }

        if (trim($this->locale) === '' || preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}$/', $this->locale) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid target locale "%s".', $this->locale));
        }

        if ($this->timeoutSec !== null && ($this->timeoutSec < 1 || $this->timeoutSec > 60)) {
            throw new InvalidArgumentException('timeoutSec must be between 1 and 60 seconds.');
        }
    }
}
