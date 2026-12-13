<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Taxonomy;

use RuntimeException;

/**
 * A taxonomy change that breaks a rule.
 */
final class TaxonomyRejected extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The taxonomy change was rejected: ' . $reason . '.');
    }
}
