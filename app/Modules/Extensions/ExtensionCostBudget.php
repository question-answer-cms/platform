<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Per-extension query, render-time, and compiled artifact budgets (PERF-008).
 */
final readonly class ExtensionCostBudget
{
    public function __construct(
        public int $maxQueriesPerRequest = 2,
        public float $maxRenderMs = 5.0,
        public int $maxCompiledBytes = 65536,
    ) {
        if ($this->maxQueriesPerRequest < 0 || $this->maxRenderMs <= 0.0 || $this->maxCompiledBytes <= 0) {
            throw new \InvalidArgumentException('Extension cost budgets must be non-negative (and render/bytes > 0).');
        }
    }
}
