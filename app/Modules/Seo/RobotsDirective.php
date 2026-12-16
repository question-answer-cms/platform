<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Page-level robots indexation directives (SEO-002, docs/SEO.md).
 *
 * `noarchive` is intentionally absent: content removal uses deletion plus HTTP 410.
 */
enum RobotsDirective: string
{
    case INDEXABLE = 'index, follow, max-image-preview:large, max-snippet:-1';
    case NOINDEX_FOLLOW = 'noindex, follow';
    case NOINDEX_NOFOLLOW = 'noindex, nofollow';

    public function isIndexable(): bool
    {
        return $this === self::INDEXABLE;
    }

    public function toMetaContent(): string
    {
        return $this->value;
    }

    public function toHeaderValue(): string
    {
        return $this->value;
    }
}
