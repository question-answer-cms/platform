<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * The value must be one of a declared set, compared strictly so "1" does not match 1.
 */
final readonly class EnumRule implements Rule
{
    /**
     * @param list<string> $allowed
     */
    public function __construct(
        public array $allowed,
    ) {
    }

    public function validate(string $field, mixed $value): ?string
    {
        // Absence is Required's concern; a value rule judges only a present value.
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || !in_array($value, $this->allowed, true)) {
            return ValidationMessages::ENUM;
        }

        return null;
    }
}
