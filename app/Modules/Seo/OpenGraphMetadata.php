<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Immutable Open Graph, article, and Twitter card metadata for one public page (SEO-004).
 */
final readonly class OpenGraphMetadata
{
    /**
     * @param list<MetaTag> $tags
     */
    public function __construct(
        public array $tags,
        public string $imageUrl,
        public bool $usingDefaultCard,
    ) {
    }

    /**
     * Render escaped `<meta>` elements suitable for `<head>`.
     */
    public function toHtml(): string
    {
        $flags = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;
        $lines = [];

        foreach ($this->tags as $tag) {
            $lines[] = sprintf(
                '<meta %s="%s" content="%s">',
                $tag->attribute,
                htmlspecialchars($tag->key, $flags, 'UTF-8'),
                htmlspecialchars($tag->content, $flags, 'UTF-8'),
            );
        }

        return implode("\n", $lines);
    }
}
