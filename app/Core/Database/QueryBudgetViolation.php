<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use QuestionAnswer\Contracts\Database\QueryProfiler;
use RuntimeException;

/**
 * A page declared more queries than its budget allows.
 *
 * The message names the route, the budget and the actual count, and lists the shapes that repeated,
 * because a CI failure that only says "too many queries" sends the reader back to a profiler instead
 * of to the line that caused it.
 */
final class QueryBudgetViolation extends RuntimeException
{
    /**
     * @param list<array{shape: string, count: int}> $repeated
     */
    public static function overBudget(string $route, int $budget, int $actual, array $repeated = []): self
    {
        $message = sprintf(
            'Route "%s" used %d queries, over its budget of %d.',
            $route,
            $actual,
            $budget
        );

        foreach ($repeated as $group) {
            $message .= sprintf(' Repeated shape (%d times): %s', $group['count'], $group['shape']);
        }

        return new self($message);
    }

    public static function unexpectedQueries(string $route, int $actual): self
    {
        return new self(sprintf(
            'Route "%s" is served from cache but issued %d queries; a cached path must issue none.',
            $route,
            $actual
        ));
    }

    public static function undeclared(string $route): self
    {
        return new self(sprintf(
            'Route "%s" declares no query budget. Every page must declare one, so a new page cannot '
            . 'silently inherit an unbounded cost.',
            $route
        ));
    }

    public static function nPlusOne(int $count, string $shape): self
    {
        return new self(sprintf(
            'Possible N+1: the same statement shape ran %d times: %s',
            $count,
            $shape
        ));
    }

    /**
     * @return list<array{shape: string, count: int}>
     */
    public static function repeatedFrom(QueryProfiler $profiler): array
    {
        return NPlusOneDetector::repeated($profiler);
    }
}
