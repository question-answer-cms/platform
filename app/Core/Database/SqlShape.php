<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

/**
 * Reduces SQL text to a shape that is safe to record.
 *
 * A query log is the most convenient place for a secret to leak by accident: an inline
 * literal in a hand-written statement, a value interpolated by a driver, or a `WHERE` clause
 * pasted from a trace. Bound values are already absent from the SQL text, but inline literals
 * are not, so every quoted string, number and hex literal is replaced before a entry is
 * stored. What remains identifies the statement for counting and N+1 detection without
 * carrying data.
 */
final class SqlShape
{
    public static function normalize(string $sql): string
    {
        // Quoted strings first, so numbers and placeholders inside them are already gone.
        $shape = preg_replace("/'(?:[^']|'')*'/", "'?'", $sql) ?? $sql;
        $shape = preg_replace('/"(?:[^"]|"")*"/', '"?"', $shape) ?? $shape;

        // Hex literals before decimal ones, or 0x1A would become 0x?.
        $shape = preg_replace('/\b0x[0-9a-fA-F]+\b/', '?', $shape) ?? $shape;

        // Numbers only where they stand alone: "col1" must keep its name.
        $shape = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $shape) ?? $shape;

        $shape = preg_replace('/\s+/', ' ', $shape) ?? $shape;

        return trim($shape);
    }
}
