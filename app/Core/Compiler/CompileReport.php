<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Compiler;

/**
 * What one compile produced.
 *
 * `version` is the stable identity of the compiled set: it changes when any artifact changes and
 * stays the same when a rebuild produces identical bytes, which is what a cache key needs.
 */
final readonly class CompileReport
{
    /**
     * @param list<string> $paths Absolute paths written, in write order (manifest last).
     */
    public function __construct(
        public array $paths,
        public string $version,
    ) {
    }
}
