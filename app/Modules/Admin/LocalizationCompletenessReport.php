<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Completeness and stale-translation report for a locale and message domain (I18N-007).
 */
final readonly class LocalizationCompletenessReport
{
    /**
     * @param list<string> $missingKeys
     * @param list<string> $staleKeys
     */
    public function __construct(
        public string $locale,
        public string $domain,
        public int $totalKeys,
        public int $translatedKeys,
        public array $missingKeys,
        public array $staleKeys,
        public float $completenessPercent,
    ) {
    }
}
