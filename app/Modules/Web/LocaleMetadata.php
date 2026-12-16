<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Web;

/**
 * Locale head and navigation metadata for a public page (canonical, hreflang, switcher).
 */
final readonly class LocaleMetadata
{
    /**
     * @param 'ltr'|'rtl'                $direction
     * @param list<HreflangLink>         $hreflangLinks
     * @param list<LanguageSwitchOption> $switcherOptions
     */
    public function __construct(
        public string $locale,
        public string $direction,
        public string $canonicalUrl,
        public array $hreflangLinks,
        public array $switcherOptions,
    ) {
    }
}
