<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Database;

use RuntimeException;
use Throwable;

/**
 * A migration that failed, with the step that failed named.
 *
 * The step is a property rather than only a message, so an installer can show the operator
 * which migration stopped the upgrade and a test can assert on it instead of on prose.
 */
final class MigrationFailed extends RuntimeException
{
    public function __construct(
        public readonly string $step,
        string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf('Migration "%s" failed: %s', $step, $reason), 0, $previous);
    }
}
