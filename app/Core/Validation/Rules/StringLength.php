<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * Character length within an inclusive range, counted in characters rather than bytes.
 */
final readonly class StringLength implements Rule
{
    public function __construct(
        public int $min = 0,
        public int $max = 255,
    ) {
    }

    public function validate(string $field, mixed $value): ?string
    {
        // Absence is Required's concern; a value rule judges only a present value.
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            return ValidationMessages::STRING_LENGTH;
        }

        $length = mb_strlen($value, 'UTF-8');

        return $length >= $this->min && $length <= $this->max
            ? null
            : ValidationMessages::STRING_LENGTH;
    }
}
