<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Jobs;

/**
 * What one bounded run did.
 *
 * `deferred` is the important field for shared hosting: it says the batch stopped because the
 * time box ran out with work still queued, which is normal on a slow host and must not be
 * reported as an error.
 */
final readonly class JobRunReport
{
    public function __construct(
        public int $processed = 0,
        public int $failed = 0,
        public int $deadLettered = 0,
        public bool $deferred = false,
    ) {
    }

    public function touched(): int
    {
        return $this->processed + $this->failed + $this->deadLettered;
    }
}
