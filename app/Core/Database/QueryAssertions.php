<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use QuestionAnswer\Contracts\Database\QueryProfiler;

/**
 * The assertions a page test makes about its query cost.
 *
 * Three questions, each a separate method so a test says what it means:
 *
 * - `withinBudget()` — did this page stay under its declared budget?
 * - `noNPlusOne()` — did it avoid repeating one shape per row?
 * - `noQueries()` — was a cached path really free?
 *
 * They are ordinary methods rather than PHPUnit assertions because the same checks belong in a
 * development-mode response header and in a CLI profiler, not only in the test suite.
 */
final class QueryAssertions
{
    public function __construct(
        private readonly QueryBudget $budget,
        private readonly int $nPlusOneThreshold = NPlusOneDetector::DEFAULT_REPEAT_THRESHOLD,
    ) {
    }

    /**
     * @throws QueryBudgetViolation
     */
    public function withinBudget(QueryProfiler $profiler, string $route): int
    {
        $allowed = $this->budget->forRoute($route);
        $actual = $profiler->queryCount();

        if ($actual > $allowed) {
            throw QueryBudgetViolation::overBudget($route, $allowed, $actual, NPlusOneDetector::repeated($profiler));
        }

        return $actual;
    }

    /**
     * A route whose budget is zero is served from cache; any query at all is a defect.
     *
     * @throws QueryBudgetViolation
     */
    public function noQueries(QueryProfiler $profiler, string $route): void
    {
        $this->budget->forRoute($route);
        $actual = $profiler->queryCount();

        if ($actual > 0) {
            throw QueryBudgetViolation::unexpectedQueries($route, $actual);
        }
    }

    /**
     * @throws QueryBudgetViolation
     */
    public function noNPlusOne(QueryProfiler $profiler): void
    {
        $repeated = NPlusOneDetector::repeated($profiler, $this->nPlusOneThreshold);

        if ($repeated !== []) {
            throw QueryBudgetViolation::nPlusOne($repeated[0]['count'], $repeated[0]['shape']);
        }
    }
}
