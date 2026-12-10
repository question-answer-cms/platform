<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Performance;

/**
 * What an operator should know about this host's OPcache, and what they may change.
 *
 * The two lists are deliberately separate. **`baselineMet`** answers one question: does the stock
 * configuration clear the floors the performance budget assumes? **`uplifts`** is everything else —
 * settings that buy something extra on a dedicated host and are never required for correctness.
 *
 * `preloadAvailable` is reported here and nowhere else influences behaviour: preloading needs a
 * persistent process and `php.ini` access, and ADR 0003 makes it an uplift. A test asserts that
 * turning it on or off does not change `baselineMet`.
 */
final readonly class OpCacheAssessment
{
    /**
     * @param list<array{setting: string, current: string, recommended: string, reason: string}> $uplifts
     * @param list<string>                                                                       $warnings
     */
    public function __construct(
        public bool $baselineMet,
        public array $uplifts = [],
        public array $warnings = [],
        public bool $preloadAvailable = false,
        public bool $fileCacheAvailable = false,
    ) {
    }

    /**
     * @return list<string>
     */
    public function upliftSettings(): array
    {
        return array_map(static fn (array $uplift): string => $uplift['setting'], $this->uplifts);
    }
}
