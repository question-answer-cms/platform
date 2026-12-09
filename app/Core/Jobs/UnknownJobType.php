<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Jobs;

use RuntimeException;

/**
 * A job type nobody registered.
 *
 * Distinct from a runtime failure because it is not retryable: the queue may have been
 * written by a build that had the handler, and retrying will not bring it back.
 */
final class UnknownJobType extends RuntimeException
{
}
