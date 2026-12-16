<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Web;

/**
 * Immutable language switcher entry for public pages (I18N-006).
 */
final readonly class LanguageSwitchOption
{
    public function __construct(
        public string $locale,
        public string $label,
        public string $href,
        public bool $active,
        public bool $translated,
    ) {
    }
}
