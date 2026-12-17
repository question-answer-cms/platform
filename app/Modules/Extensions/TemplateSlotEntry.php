<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Rendering\SafeHtml;

/**
 * Immutable template slot contribution registered by an extension (EXT-004).
 *
 * Plain string content is always escaped via Escaper::html() at render time;
 * pre-sanitized HTML must be wrapped in SafeHtml (SEC-C-02).
 */
final readonly class TemplateSlotEntry
{
    public function __construct(
        public string $extensionId,
        public string $slot,
        public string|SafeHtml $content,
        public int $priority = 0,
    ) {
    }
}
