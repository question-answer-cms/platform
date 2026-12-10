<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation;

/**
 * The message IDs a validation failure reports.
 *
 * These are keys in the "validation" translation domain, not sentences: the layer that
 * renders a form decides the language, and a rule that returned English would make the
 * error untranslatable and untestable. Using constants keeps a typo from inventing a
 * message ID that no catalogue contains.
 */
final class ValidationMessages
{
    public const string REQUIRED = 'validation.required';
    public const string STRING_LENGTH = 'validation.string_length';
    public const string NOT_AN_INTEGER = 'validation.not_an_integer';
    public const string INTEGER_RANGE = 'validation.integer_range';
    public const string ENUM = 'validation.enum';
    public const string EMAIL = 'validation.email';
    public const string URL = 'validation.url';
    public const string LOCALE = 'validation.locale';
    public const string INVALID_UTF8 = 'validation.invalid_utf8';

    private function __construct()
    {
    }
}
