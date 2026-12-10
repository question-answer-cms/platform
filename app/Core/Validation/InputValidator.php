<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Validation;

use QuestionAnswer\Contracts\Validation\Rule;
use QuestionAnswer\Contracts\Validation\ValidationResult;
use QuestionAnswer\Contracts\Validation\Validator;

/**
 * Validates untrusted input against declared rule lists.
 *
 * Two behaviours are deliberate:
 *
 * - **One message per field.** The first failing rule wins and the rest are skipped, so a
 *   user sees "too short" rather than "too short, invalid characters, not allowed" for the
 *   same field. The rule order is the author's message priority.
 * - **Only declared fields are kept.** A field absent from `$rules` is never copied into
 *   the validated data, so mass assignment cannot smuggle a column the handler did not
 *   declare.
 */
final class InputValidator implements Validator
{
    public function __construct(
        private readonly Utf8Normalizer $normalizer = new Utf8Normalizer(),
    ) {
    }

    public function validate(array $input, array $rules): ValidationResult
    {
        $validated = [];
        $errors = [];

        foreach ($rules as $field => $fieldRules) {
            $value = $input[$field] ?? null;

            if (is_string($value)) {
                $normalized = $this->normalizer->normalize($value);

                if ($normalized === null) {
                    $errors[$field][] = ValidationMessages::INVALID_UTF8;
                    continue;
                }

                $value = $normalized;
            }

            foreach ($fieldRules as $rule) {
                $error = $rule->validate($field, $value);

                if ($error !== null) {
                    $errors[$field][] = $error;
                    continue 2;
                }
            }

            if ($value !== null) {
                $validated[$field] = $value;
            }
        }

        return new ValidationResult($validated, $errors);
    }

    /**
     * Convenience for callers that hold one rule rather than a list.
     *
     * @param array<string, mixed> $input
     */
    public function passes(array $input, string $field, Rule $rule): bool
    {
        return $rule->validate($field, $input[$field] ?? null) === null;
    }
}
