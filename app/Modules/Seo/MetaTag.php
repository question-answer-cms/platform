<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Immutable HTML `<meta>` tag entry for Open Graph, article, and Twitter cards (SEO-004).
 */
final readonly class MetaTag
{
    /**
     * @param 'property'|'name' $attribute
     */
    public function __construct(
        public string $attribute,
        public string $key,
        public string $content,
    ) {
    }
}
