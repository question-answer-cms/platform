<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * The value must be present and not blank.
 *
 * A whitespace-only string is blank: a field the user filled with spaces is empty for
 * every practical purpose, and accepting it produces records with a title of " ".
 */
final readonly class Required implements Rule
{
    public function validate(string $field, mixed $value): ?string
    {
        if ($value === null) {
            return ValidationMessages::REQUIRED;
        }

        if (is_string($value) && trim($value) === '') {
            return ValidationMessages::REQUIRED;
        }

        return null;
    }
}
