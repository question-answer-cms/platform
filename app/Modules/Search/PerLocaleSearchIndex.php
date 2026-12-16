<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Localization\LocaleResolver;

/**
 * Per-locale search index with isolated locale partitions, language-aware normalization,
 * bounded fallback traversal, and explicit disclosure (I18N-008).
 *
 * Each published locale is indexed in its own partition using language-aware normalization
 * (LocaleTextNormalizer). Queries inspect the requested locale first, then walk the bounded
 * fallback chain returned by LocaleResolver (exact tag -> language-only -> default) and always
 * disclose when a fallback is used or when the requested locale is unindexed.
 */
final class PerLocaleSearchIndex
{
    public const TITLE_WEIGHT = 3;

    public const BODY_WEIGHT = 1;

    /** @var array<string, array<string, IndexedDocument>> */
    private array $partitions = [];

    private readonly LocaleTextNormalizer $normalizer;

    public function __construct(
        private readonly LocaleResolver $localeResolver,
        ?LocaleTextNormalizer $normalizer = null,
    ) {
        $this->normalizer = $normalizer ?? new LocaleTextNormalizer();
    }

    /**
     * Index or update a content node in its locale's separate partition.
     *
     * @throws SearchRejected When the document id, type or locale is invalid.
     */
    public function index(
        string $id,
        string $type,
        ?string $title,
        string $bodyText,
        string $authorId,
        string $locale,
        string $status = 'published',
        string $visibility = 'public',
        string $createdAt = '1970-01-01 00:00:00',
        int $score = 0,
        int $answerCount = 0,
        ?string $deletedAt = null,
    ): IndexedDocument {
        if (trim($id) === '') {
            throw SearchRejected::because('document identifier must not be empty');
        }

        if (!in_array($type, ['question', 'answer'], true)) {
            throw SearchRejected::because('only question and answer nodes can be indexed');
        }

        $canonicalLocale = LocaleTextNormalizer::canonicalLocale($locale);
        $normalizedTitle = $title === null ? '' : $this->normalizer->normalize($title, $canonicalLocale);
        $normalizedBody = $this->normalizer->normalize($bodyText, $canonicalLocale);

        $document = new IndexedDocument(
            id: $id,
            type: $type,
            title: $title,
            bodyText: $bodyText,
            authorId: $authorId,
            locale: $canonicalLocale,
            visibility: $visibility,
            status: $status,
            createdAt: $createdAt,
            score: $score,
            answerCount: $answerCount,
            deletedAt: $deletedAt,
            normalizedTitle: $normalizedTitle,
            normalizedBody: $normalizedBody,
        );

        $this->partitions[$canonicalLocale][$id] = $document;

        return $document;
    }

    /**
     * Remove a document from one locale partition (or all partitions when $locale is null).
     *
     * @throws SearchRejected When $locale is provided and invalid.
     */
    public function remove(string $id, ?string $locale = null): void
    {
        if ($locale !== null) {
            $canonical = LocaleTextNormalizer::canonicalLocale($locale);
            unset($this->partitions[$canonical][$id]);

            if (isset($this->partitions[$canonical]) && $this->partitions[$canonical] === []) {
                unset($this->partitions[$canonical]);
            }

            return;
        }

        foreach (array_keys($this->partitions) as $partitionLocale) {
            unset($this->partitions[$partitionLocale][$id]);

            if ($this->partitions[$partitionLocale] === []) {
                unset($this->partitions[$partitionLocale]);
            }
        }
    }

    /**
     * Canonical locale tags that currently hold at least one indexed document.
     *
     * @return list<string>
     */
    public function indexedLocales(): array
    {
        $locales = array_keys($this->partitions);
        sort($locales);

        return $locales;
    }

    /**
     * @throws SearchRejected When $locale is invalid.
     */
    public function isLocaleIndexed(string $locale): bool
    {
        $canonical = LocaleTextNormalizer::canonicalLocale($locale);

        return isset($this->partitions[$canonical]) && $this->partitions[$canonical] !== [];
    }

    /**
     * @throws SearchRejected When $locale is invalid.
     */
    public function countForLocale(string $locale): int
    {
        $canonical = LocaleTextNormalizer::canonicalLocale($locale);

        return isset($this->partitions[$canonical]) ? count($this->partitions[$canonical]) : 0;
    }

    /**
     * Search the requested locale first, then walk the documented fallback chain with disclosure.
     *
     * @param list<string> $availableLocales Installed and enabled locale allow-list.
     * @param string       $defaultLocale    Site default locale (must be in $availableLocales).
     *
     * @throws SearchRejected            When the query exceeds MAX_QUERY_LENGTH or $requestedLocale is invalid.
     * @throws \InvalidArgumentException When $availableLocales is empty or $defaultLocale is not in it.
     */
    public function search(
        Actor $actor,
        string $query,
        string $requestedLocale,
        array $availableLocales,
        string $defaultLocale,
        int $limit = 20,
    ): LocaleSearchResult {
        $canonicalRequested = LocaleTextNormalizer::canonicalLocale($requestedLocale);
        $canonicalDefault = LocaleTextNormalizer::canonicalLocale($defaultLocale);
        $limit = max(1, min($limit, SearchService::MAX_LIMIT));

        $cleanQuery = $this->assertQueryLength($query);
        $chain = $this->localeResolver->fallbackChain($canonicalRequested, $availableLocales, $canonicalDefault);
        $requestedHasIndex = $this->hasVisibleDocuments($actor, $canonicalRequested);

        if ($cleanQuery === '') {
            if (!$requestedHasIndex) {
                $fallbackLocale = $this->firstIndexedInChain($actor, $chain, $canonicalRequested) ?? $canonicalDefault;

                return new LocaleSearchResult(
                    page: new SearchPage([], null, false),
                    requestedLocale: $canonicalRequested,
                    resolvedLocale: $fallbackLocale,
                    fallbackUsed: true,
                    fallbackReason: $this->hasVisibleDocuments($actor, $fallbackLocale)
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

            if (!$this->hasVisibleDocuments($actor, $canonicalCandidate)) {
                continue;
            }

            if ($canonicalCandidate !== $canonicalRequested && $firstIndexedFallback === null) {
                $firstIndexedFallback = $canonicalCandidate;
            }

            $page = $this->searchPartition($actor, $cleanQuery, $canonicalCandidate, $limit);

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

        // No locale in the fallback chain matched the query.
        // If the requested locale was unindexed, never return silently empty: disclose it explicitly.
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

    private function searchPartition(Actor $actor, string $query, string $locale, int $limit): SearchPage
    {
        $terms = $this->normalizer->tokenize($query, $locale);

        if ($terms === []) {
            return new SearchPage([], null, false);
        }

        $documents = $this->partitions[$locale] ?? [];
        $scored = [];

        foreach ($documents as $doc) {
            if (!$this->isVisibleTo($actor, $doc)) {
                continue;
            }

            $relevance = 0;

            foreach ($terms as $term) {
                $relevance += self::TITLE_WEIGHT * substr_count($doc->normalizedTitle, $term);
                $relevance += self::BODY_WEIGHT * substr_count($doc->normalizedBody, $term);
            }

            if ($relevance > 0) {
                $scored[] = ['doc' => $doc, 'relevance' => $relevance];
            }
        }

        usort(
            $scored,
            static function (array $left, array $right): int {
                $byRelevance = $right['relevance'] <=> $left['relevance'];

                return $byRelevance !== 0 ? $byRelevance : strcmp($left['doc']->id, $right['doc']->id);
            }
        );

        $hasMore = count($scored) > $limit;
        $slice = array_slice($scored, 0, $limit);
        $results = [];

        foreach ($slice as $entry) {
            $doc = $entry['doc'];
            $results[] = [
                'id' => $doc->id,
                'type' => $doc->type,
                'title' => $doc->title,
                'snippet' => $this->snippet($doc->bodyText),
                'relevance' => (float) $entry['relevance'],
                'score' => $doc->score,
                'answerCount' => $doc->answerCount,
                'authorId' => $doc->authorId,
                'locale' => $doc->locale,
                'visibility' => $doc->visibility,
                'status' => $doc->status,
                'createdAt' => $doc->createdAt,
            ];
        }

        return new SearchPage($results, null, $hasMore);
    }

    private function hasVisibleDocuments(Actor $actor, string $locale): bool
    {
        if (!isset($this->partitions[$locale])) {
            return false;
        }

        foreach ($this->partitions[$locale] as $doc) {
            if ($this->isVisibleTo($actor, $doc)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $chain
     */
    private function firstIndexedInChain(Actor $actor, array $chain, string $excludeLocale): ?string
    {
        foreach ($chain as $candidate) {
            $canonical = LocaleTextNormalizer::canonicalLocale($candidate);

            if ($canonical !== $excludeLocale && $this->hasVisibleDocuments($actor, $canonical)) {
                return $canonical;
            }
        }

        return null;
    }

    private function isVisibleTo(Actor $actor, IndexedDocument $doc): bool
    {
        if ($doc->deletedAt !== null) {
            return false;
        }

        $isPublic = $doc->status === 'published' && $doc->visibility === 'public';
        $isOwner = $actor->isAuthenticated() && $doc->authorId === $actor->userId;

        return $isPublic || $isOwner;
    }

    /**
     * @throws SearchRejected
     */
    private function assertQueryLength(string $query): string
    {
        $query = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $query) ?? $query;
        $query = preg_replace('/\s+/u', ' ', $query) ?? $query;
        $query = trim($query);

        if (mb_strlen($query, 'UTF-8') > SearchService::MAX_QUERY_LENGTH) {
            throw SearchRejected::because(
                'the query must be at most ' . SearchService::MAX_QUERY_LENGTH . ' characters'
            );
        }

        return $query;
    }

    private function snippet(string $body): string
    {
        $body = trim($body);

        if (mb_strlen($body, 'UTF-8') <= 160) {
            return $body;
        }

        return mb_substr($body, 0, 160, 'UTF-8') . '…';
    }
}
