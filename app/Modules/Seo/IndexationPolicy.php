<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\UrlGenerator;

/**
 * Computes canonical URLs, hreflang sets, and robots directives for public and
 * non-indexable pages (SEO-002, ADR 0002 D3).
 *
 * Depends strictly on `app/Contracts/` to preserve the four-layer architecture.
 */
final class IndexationPolicy
{
    /**
     * Query keys that represent human filter/sort views and force `noindex, follow`
     * with canonical pointing to the clean parameter-free URL.
     *
     * @var list<string>
     */
    private const FILTER_PARAMS = ['sort', 'filter', 'status', 'q', 'tag', 'answered'];

    /**
     * Query keys for pagination that remain indexable and self-canonical.
     *
     * @var list<string>
     */
    private const PAGINATION_PARAMS = ['cursor', 'page'];

    /**
     * Lowercased locale tag => canonical configured locale tag.
     *
     * @var array<string, string>
     */
    private readonly array $availableMap;

    /**
     * @var list<string>
     */
    private readonly array $availableLocales;

    private readonly string $defaultLocale;

    /**
     * @param list<string> $availableLocales Installed and enabled locales.
     * @param string       $defaultLocale    Site default locale; must be in $availableLocales.
     *
     * @throws InvalidArgumentException When $availableLocales is empty or $defaultLocale is missing.
     */
    public function __construct(
        private readonly UrlGenerator $urls,
        array $availableLocales,
        string $defaultLocale,
    ) {
        if ($availableLocales === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $map = [];
        $list = [];

        foreach ($availableLocales as $tag) {
            $trimmed = trim($tag);

            if ($trimmed === '') {
                continue;
            }

            $key = strtolower($trimmed);

            if (!isset($map[$key])) {
                $map[$key] = $trimmed;
                $list[] = $trimmed;
            }
        }

        $defaultKey = strtolower(trim($defaultLocale));

        if (!isset($map[$defaultKey])) {
            throw new InvalidArgumentException(sprintf(
                'Default locale "%s" is not in the available locales list.',
                $defaultLocale
            ));
        }

        $this->availableMap = $map;
        $this->availableLocales = $list;
        $this->defaultLocale = $map[$defaultKey];
    }

    /**
     * Resolve indexation metadata for a published public page.
     *
     * - Clean pages and paginated listings (`cursor`, `page`) are indexable with a
     *   self-referencing canonical and full reciprocal hreflang set including `x-default`.
     * - Filtered/sorted views (`sort`, `filter`, `status`, `q`, etc.) carry `noindex, follow`
     *   and canonicalize to the parameter-free URL (never self-referencing + noindex).
     * - Tracking parameters (`utm_*`, `fbclid`, `gclid`, `ref`) are stripped from canonical.
     *
     * @param list<string>                             $publishedLocales
     * @param array<string, array<string, string|int>> $parametersByLocale
     * @param array<string, string|int>                $query
     *
     * @throws InvalidArgumentException When $activeLocale is not installed or not published.
     */
    public function forPublicPage(
        string $activeLocale,
        string $routeName,
        array $publishedLocales,
        array $parametersByLocale = [],
        array $query = [],
    ): PageIndexation {
        $activeKey = strtolower(trim($activeLocale));

        if (!isset($this->availableMap[$activeKey])) {
            throw new InvalidArgumentException(sprintf('Active locale "%s" is not available.', $activeLocale));
        }

        $canonicalActive = $this->availableMap[$activeKey];
        $publishedSet = [];

        foreach ($publishedLocales as $locale) {
            $key = strtolower(trim($locale));

            if (isset($this->availableMap[$key])) {
                $publishedSet[$key] = $this->availableMap[$key];
            }
        }

        if (!isset($publishedSet[$activeKey])) {
            throw new InvalidArgumentException(sprintf(
                'Locale "%s" is not published for this resource.',
                $canonicalActive
            ));
        }

        $normalizedParams = [];

        foreach ($parametersByLocale as $locale => $params) {
            $normalizedParams[strtolower(trim($locale))] = $params;
        }

        $hasFilterParams = false;
        $paginationQuery = [];

        foreach ($query as $key => $value) {
            $lower = strtolower($key);

            if (in_array($lower, self::FILTER_PARAMS, true)) {
                $hasFilterParams = true;
                continue;
            }

            if (in_array($lower, self::PAGINATION_PARAMS, true) && (string) $value !== '') {
                $paginationQuery[$key] = $value;
            }
        }

        $activeParams = $normalizedParams[$activeKey] ?? [];
        $activeParams['locale'] = $canonicalActive;

        $cleanCanonical = $this->urls->absolute($routeName, $activeParams);

        if ($hasFilterParams) {
            $requestUrl = $this->urls->absolute($routeName, $activeParams, $query);

            return new PageIndexation(
                requestUrl: $requestUrl,
                canonicalUrl: $cleanCanonical,
                robots: RobotsDirective::NOINDEX_FOLLOW,
                hreflangLinks: [],
            );
        }

        $canonicalUrl = $paginationQuery === []
            ? $cleanCanonical
            : $this->urls->absolute($routeName, $activeParams, $paginationQuery);

        $hreflangLinks = [];
        $xDefaultHref = null;
        $firstHref = null;

        foreach ($this->availableLocales as $locale) {
            $key = strtolower($locale);

            if (!isset($publishedSet[$key])) {
                continue;
            }

            $params = $normalizedParams[$key] ?? [];
            $params['locale'] = $locale;
            $href = $paginationQuery === []
                ? $this->urls->absolute($routeName, $params)
                : $this->urls->absolute($routeName, $params, $paginationQuery);

            $hreflangLinks[] = ['hreflang' => $locale, 'href' => $href];
            $firstHref ??= $href;

            if ($key === strtolower($this->defaultLocale)) {
                $xDefaultHref = $href;
            }
        }

        $hreflangLinks[] = ['hreflang' => 'x-default', 'href' => $xDefaultHref ?? $firstHref ?? $canonicalUrl];

        return new PageIndexation(
            requestUrl: $canonicalUrl,
            canonicalUrl: $canonicalUrl,
            robots: RobotsDirective::INDEXABLE,
            hreflangLinks: $hreflangLinks,
        );
    }

    /**
     * Resolve indexation metadata for non-indexable surfaces (admin, auth, search, draft, preview).
     *
     * These surfaces emit `noindex` and never emit a self-referencing canonical tag.
     */
    public function forNonIndexableSurface(string $requestUrl, bool $allowFollow = false): PageIndexation
    {
        return new PageIndexation(
            requestUrl: $requestUrl,
            canonicalUrl: null,
            robots: $allowFollow ? RobotsDirective::NOINDEX_FOLLOW : RobotsDirective::NOINDEX_NOFOLLOW,
            hreflangLinks: [],
        );
    }

    /**
     * HTTP headers for a Markdown (.md) alternate representation: `noindex` + Link canonical to HTML.
     *
     * @return array<string, string>
     */
    public function markdownAlternateHeaders(string $htmlCanonicalUrl): array
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $htmlCanonicalUrl) === 1 || preg_match('#^https?://#i', $htmlCanonicalUrl) !== 1) {
            throw new InvalidArgumentException('HTML canonical URL must be a valid http(s) URL without control characters.');
        }

        return [
            'X-Robots-Tag' => RobotsDirective::NOINDEX_FOLLOW->toHeaderValue(),
            'Link' => sprintf('<%s>; rel="canonical"', $htmlCanonicalUrl),
        ];
    }
}
