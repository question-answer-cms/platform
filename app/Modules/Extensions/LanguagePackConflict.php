<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Reported key conflict between two active language packs, resolved by declared precedence (I18N-010).
 */
final readonly class LanguagePackConflict
{
    public function __construct(
        public string $locale,
        public string $domain,
        public string $key,
        public string $winningPackId,
        public int $winningPrecedence,
        public string $overriddenPackId,
        public int $overriddenPrecedence,
    ) {
    }
}
