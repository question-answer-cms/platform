<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Enforces extension query, render-time, and compiled-artifact budgets in CI and at build time (PERF-008).
 */
final class ExtensionCostGate
{
    public function evaluate(
        string $extensionId,
        int $observedQueries,
        float $observedRenderMs,
        int $compiledBytes,
        ?ExtensionCostBudget $budget = null,
    ): ExtensionCostReport {
        $limits = $budget ?? new ExtensionCostBudget();
        $violations = [];

        if ($observedQueries > $limits->maxQueriesPerRequest) {
            $violations[] = sprintf(
                'queries %d exceeds max %d per request',
                $observedQueries,
                $limits->maxQueriesPerRequest
            );
        }

        if ($observedRenderMs > $limits->maxRenderMs) {
            $violations[] = sprintf(
                'render time %.2f ms exceeds max %.2f ms',
                $observedRenderMs,
                $limits->maxRenderMs
            );
        }

        if ($compiledBytes > $limits->maxCompiledBytes) {
            $violations[] = sprintf(
                'compiled artifact size %d bytes exceeds max %d bytes',
                $compiledBytes,
                $limits->maxCompiledBytes
            );
        }

        return new ExtensionCostReport(
            extensionId: $extensionId,
            observedQueries: $observedQueries,
            observedRenderMs: $observedRenderMs,
            compiledBytes: $compiledBytes,
            passed: $violations === [],
            violations: $violations,
        );
    }

    /**
     * @throws CostBudgetExceeded
     */
    public function assertWithinBudget(
        string $extensionId,
        int $observedQueries,
        float $observedRenderMs,
        int $compiledBytes,
        ?ExtensionCostBudget $budget = null,
    ): ExtensionCostReport {
        $report = $this->evaluate($extensionId, $observedQueries, $observedRenderMs, $compiledBytes, $budget);

        if (!$report->passed) {
            throw new CostBudgetExceeded($report);
        }

        return $report;
    }
}
