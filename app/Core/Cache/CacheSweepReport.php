<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

/**
 * What one sweep inspected and removed.
 *
 * `deferred` means the sweep stopped on its own bound rather than reaching the end of the directory
 * — the normal outcome on a large cache, and the reason the sweep is a job that runs repeatedly
 * rather than a request-path step.
 */
final readonly class CacheSweepReport
{
    public function __construct(
        public int $inspected = 0,
        public int $removed = 0,
        public bool $deferred = false,
    ) {
    }
}
