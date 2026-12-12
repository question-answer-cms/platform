<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use RuntimeException;

/**
 * A question write that breaks a rule.
 */
final class QuestionRejected extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('The question change was rejected: ' . $reason . '.');
    }
}
