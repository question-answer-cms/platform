<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * An integer within an inclusive range.
 *
 * A form sends strings, so a digits-only string is accepted and compared numerically — but
 * "12abc", "1e3", " 12" and "0x10" are rejected rather than coerced, because casting them
 * silently is how an out-of-range or negative value slips past a range check.
 */
final readonly class IntegerRange implements Rule
{
    public function __construct(
        public int $min = PHP_INT_MIN,
        public int $max = PHP_INT_MAX,
    ) {
    }

    public function validate(string $field, mixed $value): ?string
    {
        // Absence is Required's concern; a value rule judges only a present value.
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            $integer = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $integer = (int) $value;
        } else {
            return ValidationMessages::NOT_AN_INTEGER;
        }

        return $integer >= $this->min && $integer <= $this->max
            ? null
            : ValidationMessages::INTEGER_RANGE;
    }
}
