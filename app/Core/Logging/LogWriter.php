<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

/**
 * Where a formatted log line goes.
 *
 * Separating this from the logger keeps formatting and durability independent: the logger decides
 * what a line says, the writer decides when a file is rotated, pruned or appended under a lock.
 */
interface LogWriter
{
    /**
     * Append one already-formatted line.
     *
     * Implementations must not throw for ordinary I/O failure: a logger that takes down the
     * request it observes is worse than a lost line.
     */
    public function write(string $line): void;
}
