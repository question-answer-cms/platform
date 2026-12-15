<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use RuntimeException;

/**
 * A search query that breaks a rule.
 */
final class SearchRejected extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The search was rejected: ' . $reason . '.');
    }
}
