<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Localization\LocaleResolver;

/**
 * Database-backed per-locale search service with bounded fallback and disclosure (I18N-008).
 *
 * Delegates per-locale FULLTEXT queries to SearchService::searchFiltered() using language-aware
 * normalized query text, inspects the bounded LocaleResolver fallback chain in order, and ensures
 * an unindexed requested locale never returns silently empty results.
 */
final class LocalizedSearchService
{
    private readonly LocaleTextNormalizer $normalizer;

    public function __construct(
        private readonly Connection $connection,
        private readonly SearchService $searchService,
        private readonly LocaleResolver $localeResolver,
        ?LocaleTextNormalizer $normalizer = null,
    ) {
        $this->normalizer = $normalizer ?? new LocaleTextNormalizer();
    }

    /**
     * Search the requested locale first, then the documented fallback chain with disclosure.
     *
     * @param list<string> $availableLocales Installed and enabled locale allow-list.
     * @param string       $defaultLocale    Site default locale (must be in $availableLocales).
     *
     * @throws SearchRejected            When the query or locale tag is invalid.
     * @throws \InvalidArgumentException When $availableLocales is empty or $defaultLocale is not in it.
     */
    public function search(
        Actor $actor,
        SearchQuery $query,
        string $requestedLocale,
        array $availableLocales,
        string $defaultLocale,
    ): LocaleSearchResult {
        $canonicalRequested = LocaleTextNormalizer::canonicalLocale($requestedLocale);
        $canonicalDefault = LocaleTextNormalizer::canonicalLocale($defaultLocale);
        $normalizedInput = $this->searchService->normalise($query->text);

        $chain = $this->localeResolver->fallbackChain($canonicalRequested, $availableLocales, $canonicalDefault);
        $requestedHasIndex = $this->localeHasIndexedContent($actor, $canonicalRequested);

        if ($normalizedInput === '') {
            if (!$requestedHasIndex) {
                $fallbackLocale = $this->firstIndexedInChain($actor, $chain, $canonicalRequested) ?? $canonicalDefault;
                $fallbackIndexed = $this->localeHasIndexedContent($actor, $fallbackLocale);

                return new LocaleSearchResult(
                    page: new SearchPage([], null, false),
                    requestedLocale: $canonicalRequested,
                    resolvedLocale: $fallbackLocale,
                    fallbackUsed: true,
                    fallbackReason: $fallbackIndexed
                        ? LocaleSearchResult::REASON_LOCALE_UNINDEXED
                        : LocaleSearchResult::REASON_NO_INDEXED_LOCALES,
                    unindexedRequestedLocale: true,
                    searchedLocales: $chain,
                    disclosure: sprintf(
                        'Search index for locale "%s" is not yet populated; fallback locale is "%s".',
                        $canonicalRequested,
                        $fallbackLocale
                    ),
                );
            }

            return new LocaleSearchResult(
                page: new SearchPage([], null, false),
                requestedLocale: $canonicalRequested,
                resolvedLocale: $canonicalRequested,
                fallbackUsed: false,
                fallbackReason: null,
                unindexedRequestedLocale: false,
                searchedLocales: [$canonicalRequested],
                disclosure: null,
            );
        }

        $searchedLocales = [];
        $firstIndexedFallback = null;

        foreach ($chain as $candidate) {
            $canonicalCandidate = LocaleTextNormalizer::canonicalLocale($candidate);
            $searchedLocales[] = $canonicalCandidate;

            if (!$this->localeHasIndexedContent($actor, $canonicalCandidate)) {
                continue;
            }

            if ($canonicalCandidate !== $canonicalRequested && $firstIndexedFallback === null) {
                $firstIndexedFallback = $canonicalCandidate;
            }

            $localeQueryText = $this->normalizer->normalize($normalizedInput, $canonicalCandidate);

            if ($localeQueryText === '') {
                continue;
            }

            $scopedQuery = new SearchQuery(
                text: $localeQueryText,
                topic: $query->topic,
                status: $query->status,
                createdAfter: $query->createdAfter,
                createdBefore: $query->createdBefore,
                answered: $query->answered,
                limit: $query->limit,
                cursor: $canonicalCandidate === $canonicalRequested ? $query->cursor : null,
                locale: $canonicalCandidate,
            );

            $page = $this->searchService->searchFiltered($actor, $scopedQuery);

            if ($page->results !== []) {
                $isFallback = $canonicalCandidate !== $canonicalRequested;
                $reason = null;
                $disclosure = null;

                if ($isFallback) {
                    $reason = $requestedHasIndex
                        ? LocaleSearchResult::REASON_NO_MATCHES_IN_REQUESTED
                        : LocaleSearchResult::REASON_LOCALE_UNINDEXED;

                    $disclosure = $requestedHasIndex
                        ? sprintf(
                            'No matches found in locale "%s"; showing fallback results from "%s".',
                            $canonicalRequested,
                            $canonicalCandidate
                        )
                        : sprintf(
                            'Search index for locale "%s" is not yet populated; showing fallback results from "%s".',
                            $canonicalRequested,
                            $canonicalCandidate
                        );
                }

                return new LocaleSearchResult(
                    page: $page,
                    requestedLocale: $canonicalRequested,
                    resolvedLocale: $canonicalCandidate,
                    fallbackUsed: $isFallback,
                    fallbackReason: $reason,
                    unindexedRequestedLocale: !$requestedHasIndex,
                    searchedLocales: $searchedLocales,
                    disclosure: $disclosure,
                );
            }
        }

        if (!$requestedHasIndex) {
            $resolved = $firstIndexedFallback ?? $canonicalDefault;
            $reason = $firstIndexedFallback !== null
                ? LocaleSearchResult::REASON_LOCALE_UNINDEXED
                : LocaleSearchResult::REASON_NO_INDEXED_LOCALES;
            $disclosure = $firstIndexedFallback !== null
                ? sprintf(
                    'Search index for locale "%s" is not yet populated; searched fallback locale "%s" with no matches.',
                    $canonicalRequested,
                    $firstIndexedFallback
                )
                : sprintf(
                    'Search index for locale "%s" and its fallback chain (%s) is not yet populated.',
                    $canonicalRequested,
                    implode(', ', $searchedLocales)
                );

            return new LocaleSearchResult(
                page: new SearchPage([], null, false),
                requestedLocale: $canonicalRequested,
                resolvedLocale: $resolved,
                fallbackUsed: true,
                fallbackReason: $reason,
                unindexedRequestedLocale: true,
                searchedLocales: $searchedLocales,
                disclosure: $disclosure,
            );
        }

        return new LocaleSearchResult(
            page: new SearchPage([], null, false),
            requestedLocale: $canonicalRequested,
            resolvedLocale: $canonicalRequested,
            fallbackUsed: false,
            fallbackReason: null,
            unindexedRequestedLocale: false,
            searchedLocales: $searchedLocales,
            disclosure: null,
        );
    }

    /**
     * Check whether the given locale has at least one visible searchable node in content_nodes.
     */
    private function localeHasIndexedContent(Actor $actor, string $locale): bool
    {
        $actorId = $actor->userId ?? '';

        $row = $this->connection->fetchOne(
            "SELECT 1 AS indexed FROM content_nodes "
            . "WHERE locale = ? AND type IN ('question', 'answer') AND deleted_at IS NULL "
            . "AND ((status = 'published' AND visibility = 'public') OR author_id = ?) "
            . 'LIMIT 1',
            [$locale, $actorId]
        );

        return $row !== null;
    }

    /**
     * @param list<string> $chain
     */
    private function firstIndexedInChain(Actor $actor, array $chain, string $excludeLocale): ?string
    {
        foreach ($chain as $candidate) {
            $canonical = LocaleTextNormalizer::canonicalLocale($candidate);

            if ($canonical !== $excludeLocale && $this->localeHasIndexedContent($actor, $canonical)) {
                return $canonical;
            }
        }

        return null;
    }
}
