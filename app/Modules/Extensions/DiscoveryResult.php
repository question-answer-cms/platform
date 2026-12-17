<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Outcome of an install-time extension discovery scan (EXT-001).
 */
final readonly class DiscoveryResult
{
    /**
     * @param list<DiscoveredExtension>       $discovered Validated extensions in deterministic order.
     * @param array<string, ManifestRejected> $refused    Map of directory name to refusal reason.
     */
    public function __construct(
        public array $discovered,
        public array $refused,
    ) {
    }
}
