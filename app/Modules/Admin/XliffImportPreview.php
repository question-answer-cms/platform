<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Dry-run validation and diff preview for an XLIFF 2.0 import (I18N-007).
 */
final readonly class XliffImportPreview
{
    /**
     * @param array<string, string> $additions Key => target message to be added.
     * @param array<string, array{previous: string, next: string}> $updates Key => before/after diff.
     * @param list<string> $unchanged Keys whose target matches the existing value.
     * @param list<string> $errors Validation errors blocking import.
     */
    public function __construct(
        public string $sourceLocale,
        public string $targetLocale,
        public array $additions,
        public array $updates,
        public array $unchanged,
        public array $errors,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
