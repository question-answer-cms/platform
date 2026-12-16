<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable configuration record for an installed locale (I18N-007).
 */
final readonly class LocaleConfigRecord
{
    public function __construct(
        public string $locale,
        public string $label,
        public bool $enabled,
        public bool $isDefault,
        public string $direction = 'ltr',
    ) {
    }
}
