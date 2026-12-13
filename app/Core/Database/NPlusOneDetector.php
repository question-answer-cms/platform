<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use QuestionAnswer\Contracts\Database\QueryProfiler;

/**
 * Finds repeated statement shapes in a request's query log.
 *
 * N+1 has a shape: one query for a list, then the *same* statement once per row. Counting total
 * queries alone cannot distinguish that from a page that legitimately runs one query per widget, so
 * the detector **normalises** each statement — literals and parameter lists collapse to a single
 * placeholder — and reports shapes that repeat beyond a threshold.
 *
 * Two shapes repeating is not automatically a bug: two identical lookups for two different ids is
 * exactly what a small N+1 looks like. The threshold is configurable for that reason, and the default
 * of two repeated occurrences of the same shape (that is, three executions) catches the pattern while
 * tolerating a pair.
 */
final class NPlusOneDetector
{
    public const DEFAULT_REPEAT_THRESHOLD = 3;

    /**
     * @return list<array{shape: string, count: int}>
     */
    public static function repeated(QueryProfiler $profiler, int $threshold = self::DEFAULT_REPEAT_THRESHOLD): array
    {
        $counts = [];

        foreach ($profiler->entries() as $entry) {
            $shape = self::normalise($entry['sql']);
            $counts[$shape] = ($counts[$shape] ?? 0) + 1;
        }

        $repeated = [];

        foreach ($counts as $shape => $count) {
            if ($count >= $threshold) {
                $repeated[] = ['shape' => $shape, 'count' => $count];
            }
        }

        usort($repeated, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $repeated;
    }

    /**
     * Collapse a statement to the shape that identifies it.
     *
     * String and numeric literals become `?`, `IN (?, ?, ?)` becomes `IN (?)`, and whitespace is
     * normalised — so `WHERE id = 1` and `WHERE id = 2` are the same shape, which is the whole point.
     */
    public static function normalise(string $sql): string
    {
        $shape = trim($sql);

        // Quoted literals first, so a digit inside a string is not treated as a number.
        $shape = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", '?', $shape) ?? $shape;
        $shape = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '?', $shape) ?? $shape;

        // A parameter list has no bearing on the shape.
        $shape = preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?)', $shape) ?? $shape;

        // Bare numbers, but not inside an identifier such as "utf8mb4".
        $shape = preg_replace('/(?<![A-Za-z0-9_])\d+(?![A-Za-z0-9_])/', '?', $shape) ?? $shape;

        // Named placeholders differ per caller; the shape does not.
        $shape = preg_replace('/:[a-zA-Z_][a-zA-Z0-9_]*/', '?', $shape) ?? $shape;

        return trim(preg_replace('/\s+/', ' ', $shape) ?? $shape);
    }
}
