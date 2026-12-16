<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Seo\SitemapSource;

/**
 * Keyset-paginated SitemapSource that enforces strict public-only visibility (SEC-D-04).
 *
 * Any record whose visibility is not `Visibility::PUBLIC` (draft, private, moderated,
 * deleted) is dropped before it can ever reach a sitemap shard, and `lastmod` is always
 * anchored to the document's content revision timestamp.
 */
final class PublicDocumentSitemapSource implements SitemapSource
{
    /**
     * @var callable(string, ?string, int): iterable<int, array{loc: string, lastmod: string, visibility: Visibility}>
     */
    private $pageFetcher;

    /**
     * @var callable(string): ?string
     */
    private $lastModifiedResolver;

    /**
     * @param string                                                                                                      $name                 Shard type name (e.g. "questions", "topics", "pages").
     * @param callable(string, ?string, int): iterable<int, array{loc: string, lastmod: string, visibility: Visibility}> $pageFetcher          Keyset-paginated fetcher returning records ordered stably by `loc`.
     * @param callable(string): ?string                                                                                   $lastModifiedResolver Returns newest public revision timestamp for a locale, or null when empty.
     *
     * @throws InvalidArgumentException When $name is not a valid lowercase shard identifier.
     */
    public function __construct(
        private readonly string $name,
        callable $pageFetcher,
        callable $lastModifiedResolver,
    ) {
        if (preg_match('/^[a-z][a-z0-9-]{0,63}$/', $this->name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid sitemap shard name "%s".', $this->name));
        }

        $this->pageFetcher = $pageFetcher;
        $this->lastModifiedResolver = $lastModifiedResolver;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function entries(string $locale, ?string $cursor, int $limit): iterable
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Sitemap page limit must be at least 1.');
        }

        foreach (($this->pageFetcher)($locale, $cursor, $limit) as $record) {
            if (!$record['visibility']->isPublic()) {
                continue;
            }

            yield [
                'loc' => $record['loc'],
                'lastmod' => $record['lastmod'],
            ];
        }
    }

    public function lastModified(string $locale): ?string
    {
        return ($this->lastModifiedResolver)($locale);
    }
}
