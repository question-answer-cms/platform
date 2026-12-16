<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Search;

/**
 * Result of a locale-aware search with explicit fallback and unindexed-locale disclosure (I18N-008).
 *
 * Clients can always distinguish "results in the requested locale" from "fallback results because
 * the requested locale was unindexed or had no matches". An unindexed requested locale never
 * produces a silent empty response: unindexedRequestedLocale is true and disclosure is non-empty.
 */
final readonly class LocaleSearchResult
{
    public const REASON_LOCALE_UNINDEXED = 'locale_unindexed';

    public const REASON_NO_MATCHES_IN_REQUESTED = 'no_matches_in_requested_locale';

    public const REASON_NO_INDEXED_LOCALES = 'no_indexed_locales';

    /**
     * @param list<string> $searchedLocales Ordered locales inspected while resolving the query.
     */
    public function __construct(
        public SearchPage $page,
        public string $requestedLocale,
        public string $resolvedLocale,
        public bool $fallbackUsed,
        public ?string $fallbackReason,
        public bool $unindexedRequestedLocale,
        public array $searchedLocales,
        public ?string $disclosure,
    ) {
    }

    /**
     * Structured metadata suitable for Web, REST and MCP payloads (docs/I18N.md).
     *
     * @return array{
     *     requestedLocale: string,
     *     resolvedLocale: string,
     *     fallbackUsed: bool,
     *     fallbackReason: string|null,
     *     unindexedRequestedLocale: bool,
     *     searchedLocales: list<string>,
     *     disclosure: string|null
     * }
     */
    public function toMetadata(): array
    {
        return [
            'requestedLocale' => $this->requestedLocale,
            'resolvedLocale' => $this->resolvedLocale,
            'fallbackUsed' => $this->fallbackUsed,
            'fallbackReason' => $this->fallbackReason,
            'unindexedRequestedLocale' => $this->unindexedRequestedLocale,
            'searchedLocales' => $this->searchedLocales,
            'disclosure' => $this->disclosure,
        ];
    }
}
