<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation\Rules;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Core\Validation\ValidationMessages;

/**
 * A BCP 47 language tag in its common forms: language, optional script, optional region.
 *
 * Accepts `en`, `de-DE`, `zh-Hant-TW` and `es-419`. It does not consult a full registry —
 * the locale must also exist in the catalogue before it is offered, so an unknown but
 * well-formed tag degrades to the fallback locale rather than failing validation.
 */
final readonly class Locale implements Rule
{
    private const PATTERN = '/^[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|[0-9]{3}))?$/';

    public function validate(string $field, mixed $value): ?string
    {
        // Absence is Required's concern; a value rule judges only a present value.
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            return ValidationMessages::LOCALE;
        }

        return null;
    }
}
