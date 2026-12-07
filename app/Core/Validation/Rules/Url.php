<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * An absolute http(s) URL with a host.
 *
 * Only `http` and `https` are allowed. `javascript:`, `data:`, `file:` and protocol-relative
 * forms are rejected here as well as at the escaping sink, because a stored URL is rendered
 * in places the escaper cannot see — a feed, an email, an API response.
 */
final readonly class Url implements Rule
{
    public function validate(string $field, mixed $value): ?string
    {
        // Absence is Required's concern; a value rule judges only a present value.
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || $value === '') {
            return ValidationMessages::URL;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return ValidationMessages::URL;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        $host = parse_url($value, PHP_URL_HOST);

        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            return ValidationMessages::URL;
        }

        return null;
    }
}
