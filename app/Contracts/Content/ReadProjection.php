<?php

declare(strict_types=1);

namespace QuestionAnswer\Contracts\Content;

/**
 * Cached, serializable read-model projection assembled once per resource and locale
 * and shared across HTML, Markdown, JSON-LD, feeds and sitemaps (ADR 0003 D3, PERF-004).
 *
 * Cache key MUST incorporate resourceType, resourceId, locale, revisionHash and visibility.
 *
 * A question's projection carries its whole visible thread (answers,
 * clarifications, replies, accepted answer), so for a thread root the
 * revisionHash is the thread version: it changes when any visible node under
 * the root changes, not only when the question itself is edited. High-churn
 * counters such as vote scores are not part of it; they are read from a short
 * TTL fragment so voting does not invalidate the page and every artifact.
 *
 * Building this key needs the current revisionHash. Readers resolve it from a
 * small pointer entry (type, id, locale, visibility -> revisionHash) that is
 * invalidated by tag, so a warm read issues no query.
 *
 * See docs/FRAMEWORK_PERFORMANCE.md (section 6) and ADR 0003.
 */
final readonly class ReadProjection
{
    /**
     * @param DocumentModel        $document        Canonical structured document.
     * @param list<string>         $publishedLocales Published sibling locales for hreflang reciprocity.
     * @param array<string, mixed> $metadata        Topic, vote counts, accepted answer ID, breadcrumbs, etc.
     */
    public function __construct(
        public DocumentModel $document,
        public array $publishedLocales = [],
        public array $metadata = [],
    ) {
    }

    public function cacheKey(int $schemaVersion = 1): string
    {
        return sprintf(
            'proj:v%d:%s:%s:%s:%s:%s',
            $schemaVersion,
            $this->document->resourceType,
            $this->document->resourceId,
            $this->document->locale,
            $this->document->revisionHash,
            $this->document->visibility->value,
        );
    }
}
