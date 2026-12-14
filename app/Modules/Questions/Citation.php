<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * A citation: where a claim came from and when it was read.
 *
 * A citation is a **source**, not a bookmark: the URL must be an absolute http or https address, the
 * title is what a reader sees, and the date accessed is when the page was actually read — which is what
 * makes a later change to the page detectable.
 *
 * `verified` records that an editor checked the link; a citation that nobody has checked is labelled
 * as such rather than presented with the same weight as one that was.
 */
final readonly class Citation
{
    public function __construct(
        public string $id,
        public string $url,
        public string $title,
        public string $accessedAt,
        public bool $verified,
    ) {
    }
}
