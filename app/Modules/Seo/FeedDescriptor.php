<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Immutable metadata describing one Atom/JSON syndication feed (SEO-006).
 */
final readonly class FeedDescriptor
{
    public function __construct(
        public string $id,
        public string $title,
        public string $homePageUrl,
        public string $atomUrl,
        public string $jsonFeedUrl,
        public string $locale,
        public ?string $nextAtomUrl = null,
        public ?string $nextJsonUrl = null,
        public ?string $description = null,
    ) {
    }
}
