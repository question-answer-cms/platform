<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use RuntimeException;

/**
 * A content write that breaks a structural rule.
 *
 * The reason names the rule, not the data: "an answer cannot be the parent of a question" is useful
 * to a developer and harmless to an attacker, while echoing ids and types back tells an unauthorised
 * caller what exists.
 */
final class ContentNodeRejected extends RuntimeException
{
    public static function because(string $rule): self
    {
        return new self('The content change was rejected: ' . $rule . '.');
    }
}
