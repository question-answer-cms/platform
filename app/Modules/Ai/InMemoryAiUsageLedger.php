<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;

/**
 * In-memory `AiUsageLedger` implementation for unit tests and single-request scopes (AI-002).
 */
final class InMemoryAiUsageLedger implements AiUsageLedger
{
    /**
     * @var array<string, array{tokens: int, costMicroUsd: int}>
     */
    private array $periods = [];

    public function monthlyTokens(string $yearMonth): int
    {
        return $this->periods[$yearMonth]['tokens'] ?? 0;
    }

    public function monthlyCostMicroUsd(string $yearMonth): int
    {
        return $this->periods[$yearMonth]['costMicroUsd'] ?? 0;
    }

    public function record(string $yearMonth, int $tokens, int $costMicroUsd): void
    {
        if (preg_match('/^\d{4}-\d{2}$/', $yearMonth) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid yearMonth "%s"; expected YYYY-MM.', $yearMonth));
        }

        if ($tokens < 0 || $costMicroUsd < 0) {
            throw new InvalidArgumentException('Recorded usage values must be non-negative.');
        }

        $current = $this->periods[$yearMonth] ?? ['tokens' => 0, 'costMicroUsd' => 0];
        $current['tokens'] += $tokens;
        $current['costMicroUsd'] += $costMicroUsd;
        $this->periods[$yearMonth] = $current;
    }
}
