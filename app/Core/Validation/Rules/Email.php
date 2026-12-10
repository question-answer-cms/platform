<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * A syntactically plausible email address, bounded to the maximum legal length.
 *
 * `filter_var` is a syntax check, not a deliverability check: the only proof an address
 * works is a confirmation mail, which the auth flow already sends. The length bound is
 * here because an address longer than 254 characters cannot be valid and some validators
 * happily accept one.
 */
final readonly class Email implements Rule
{
    public function __construct(
        public int $maxLength = 254,
    ) {
    }

    public function validate(string $field, mixed $value): ?string
    {
        // Absence is Required's concern; a value rule judges only a present value.
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || $value === '' || strlen($value) > $this->maxLength) {
            return ValidationMessages::EMAIL;
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return ValidationMessages::EMAIL;
        }

        return null;
    }
}
