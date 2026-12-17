<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Result of evaluating an extension against ExtensionCostBudget (PERF-008).
 */
final readonly class ExtensionCostReport
{
    /**
     * @param list<string> $violations
     */
    public function __construct(
        public string $extensionId,
        public int $observedQueries,
        public float $observedRenderMs,
        public int $compiledBytes,
        public bool $passed,
        public array $violations,
    ) {
    }
}
