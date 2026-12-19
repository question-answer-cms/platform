<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * Administrator-configured AI cost limits, token caps, timeouts, and data-privacy
 * policy (AI-002).
 *
 * Uses integer micro-USD (1 USD = 1,000,000 micro-USD) to avoid floating-point drift.
 */
final readonly class AiBudgetPolicy
{
    public const MAX_TIMEOUT_SEC = 60;

    public function __construct(
        public int $maxTokensPerRequest = 2048,
        public int $maxMonthlyTokens = 500000,
        public int $maxRequestCostMicroUsd = 50000,
        public int $maxMonthlyCostMicroUsd = 5000000,
        public int $costPer1kInputMicroUsd = 500,
        public int $costPer1kOutputMicroUsd = 1500,
        public int $timeoutSec = 15,
        public bool $redactPersonalData = true,
        public bool $redactSecrets = true,
        public bool $allowPrivateContent = false,
        public string $dataPolicyVersion = '1.0',
    ) {
        if ($this->maxTokensPerRequest < 1) {
            throw new InvalidArgumentException('maxTokensPerRequest must be >= 1.');
        }

        if ($this->maxMonthlyTokens < 1) {
            throw new InvalidArgumentException('maxMonthlyTokens must be >= 1.');
        }

        if ($this->maxRequestCostMicroUsd < 0 || $this->maxMonthlyCostMicroUsd < 0) {
            throw new InvalidArgumentException('Cost caps must be non-negative.');
        }

        if ($this->costPer1kInputMicroUsd < 0 || $this->costPer1kOutputMicroUsd < 0) {
            throw new InvalidArgumentException('Per-1k token prices must be non-negative.');
        }

        if ($this->timeoutSec < 1 || $this->timeoutSec > self::MAX_TIMEOUT_SEC) {
            throw new InvalidArgumentException(sprintf('timeoutSec must be between 1 and %d.', self::MAX_TIMEOUT_SEC));
        }

        if (trim($this->dataPolicyVersion) === '') {
            throw new InvalidArgumentException('dataPolicyVersion must not be empty.');
        }
    }

    /**
     * Conservative pre-flight token estimator for a single string (~4 bytes per token).
     */
    public function estimateTextTokens(string $text): int
    {
        $bytes = strlen($text);

        return $bytes === 0 ? 0 : (int) ceil($bytes / 4);
    }

    /**
     * Conservative pre-flight prompt token estimate across all request messages.
     */
    public function estimatePromptTokens(AiCompletionRequest $request): int
    {
        $tokens = 0;

        foreach ($request->messages as $message) {
            // 4-token per-message framing overhead + conservative content estimate.
            $tokens += 4 + $this->estimateTextTokens($message->content);
        }

        return $tokens;
    }

    /**
     * Upper-bound cost in micro-USD (ceiling-rounded so caps fail closed).
     */
    public function estimateCostMicroUsd(int $promptTokens, int $completionTokens): int
    {
        $inputCost = $promptTokens > 0
            ? (int) ceil(($promptTokens * $this->costPer1kInputMicroUsd) / 1000)
            : 0;
        $outputCost = $completionTokens > 0
            ? (int) ceil(($completionTokens * $this->costPer1kOutputMicroUsd) / 1000)
            : 0;

        return $inputCost + $outputCost;
    }
}
