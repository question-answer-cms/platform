<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;

/**
 * Immutable indexation metadata for a rendered page (SEO-002).
 *
 * Enforces two structural invariants at construction time:
 * 1. Every indexable page carries a self-referencing canonical URL and a non-empty
 *    reciprocal hreflang set.
 * 2. `noindex` never appears on a self-referencing canonical page.
 */
final readonly class PageIndexation
{
    /**
     * @param list<array{hreflang: string, href: string}> $hreflangLinks
     *
     * @throws InvalidArgumentException When an indexation invariant is violated.
     */
    public function __construct(
        public string $requestUrl,
        public ?string $canonicalUrl,
        public RobotsDirective $robots,
        public array $hreflangLinks,
    ) {
        if ($this->robots->isIndexable()) {
            if ($this->canonicalUrl === null || $this->canonicalUrl !== $this->requestUrl) {
                throw new InvalidArgumentException(
                    'Every indexable page must emit a self-referencing canonical URL.'
                );
            }

            if ($this->hreflangLinks === []) {
                throw new InvalidArgumentException(
                    'Every indexable page must emit a non-empty hreflang set.'
                );
            }
        } elseif ($this->canonicalUrl !== null && $this->canonicalUrl === $this->requestUrl) {
            throw new InvalidArgumentException(
                'noindex must never appear on a self-referencing canonical page.'
            );
        }
    }

    public function isCanonicalPage(): bool
    {
        return $this->canonicalUrl !== null && $this->canonicalUrl === $this->requestUrl;
    }
}
