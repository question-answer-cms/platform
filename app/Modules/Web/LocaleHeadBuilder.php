<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Web;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\UrlGenerator;

/**
 * Builds self-referencing canonical URLs, reciprocal hreflang sets with x-default,
 * and language switcher links for public pages (I18N-006, ADR 0001 D4).
 *
 * Depends strictly on `app/Contracts/` to preserve the four-layer architecture.
 */
final class LocaleHeadBuilder
{
    /**
     * Lowercased locale => canonical configured locale tag.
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
     * @var array<string, string>
     */
    private readonly array $localeLabels;

    /**
     * @var array<string, 'ltr'|'rtl'>
     */
    private readonly array $localeDirections;

    /**
     * @param list<string>               $availableLocales Installed and enabled locales in display order.
     * @param string                     $defaultLocale    Site default locale; must be in $availableLocales.
     * @param array<string, string>      $localeLabels     Optional human-readable labels keyed by locale tag.
     * @param array<string, 'ltr'|'rtl'> $localeDirections Optional text directions keyed by locale tag.
     *
     * @throws InvalidArgumentException When $availableLocales is empty or $defaultLocale is not in $availableLocales.
     */
    public function __construct(
        private readonly UrlGenerator $urls,
        array $availableLocales,
        string $defaultLocale,
        array $localeLabels = [],
        array $localeDirections = [],
    ) {
        if ($availableLocales === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $map = [];
        $canonicalList = [];

        foreach ($availableLocales as $tag) {
            $trimmed = trim($tag);

            if ($trimmed === '') {
                continue;
            }

            $key = strtolower($trimmed);

            if (!isset($map[$key])) {
                $map[$key] = $trimmed;
                $canonicalList[] = $trimmed;
            }
        }

        $defaultKey = strtolower(trim($defaultLocale));

        if (!isset($map[$defaultKey])) {
            throw new InvalidArgumentException(sprintf(
                'Default locale "%s" is not in the available locales list.',
                $defaultLocale
            ));
        }

        $labels = [];

        foreach ($localeLabels as $tag => $label) {
            $labels[strtolower(trim($tag))] = $label;
        }

        $directions = [];

        foreach ($localeDirections as $tag => $dir) {
            $directions[strtolower(trim($tag))] = $dir;
        }

        $this->availableMap = $map;
        $this->availableLocales = $canonicalList;
        $this->defaultLocale = $map[$defaultKey];
        $this->localeLabels = $labels;
        $this->localeDirections = $directions;
    }

    /**
     * Build canonical, reciprocal hreflang links (including x-default), and switcher options.
     *
     * Only published translations that are also installed/enabled appear in `hreflang`.
     * Requesting a locale that is not installed or not published throws so the caller
     * returns 404 rather than silently redirecting to the default locale.
     *
     * @param string                                   $activeLocale       Current page locale.
     * @param string                                   $routeName          Named route for the current page.
     * @param list<string>                             $publishedLocales   Locales with published content for this page.
     * @param array<string, array<string, string|int>> $parametersByLocale Route parameters keyed by locale (e.g. per-locale slugs).
     * @param array<string, string|int>                $query              Preserved query parameters for the language switcher.
     * @param string|null                              $fallbackRouteName  Route for switcher fallback when a locale lacks a translation.
     * @param array<string, string|int>                $fallbackParameters Parameters for the fallback route.
     *
     * @throws InvalidArgumentException When $activeLocale is not installed or not published.
     */
    public function forPage(
        string $activeLocale,
        string $routeName,
        array $publishedLocales,
        array $parametersByLocale = [],
        array $query = [],
        ?string $fallbackRouteName = null,
        array $fallbackParameters = [],
    ): LocaleMetadata {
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
                'No published translation exists for locale "%s".',
                $canonicalActive
            ));
        }

        $normalizedParams = [];

        foreach ($parametersByLocale as $locale => $params) {
            $normalizedParams[strtolower(trim($locale))] = $params;
        }

        $activeParams = $normalizedParams[$activeKey] ?? [];
        $activeParams['locale'] = $canonicalActive;
        $canonicalUrl = $this->urls->absolute($routeName, $activeParams);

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
            $absoluteHref = $this->urls->absolute($routeName, $params);

            $hreflangLinks[] = new HreflangLink($locale, $absoluteHref);
            $firstHref ??= $absoluteHref;

            if ($key === strtolower($this->defaultLocale)) {
                $xDefaultHref = $absoluteHref;
            }
        }

        $hreflangLinks[] = new HreflangLink('x-default', $xDefaultHref ?? $firstHref ?? $canonicalUrl);

        $switcherOptions = [];

        foreach ($this->availableLocales as $locale) {
            $key = strtolower($locale);
            $isPublished = isset($publishedSet[$key]);

            if ($isPublished) {
                $params = $normalizedParams[$key] ?? [];
                $params['locale'] = $locale;
                $href = $this->urls->path($routeName, $params, $query);
            } elseif ($fallbackRouteName !== null) {
                $params = $fallbackParameters;
                $params['locale'] = $locale;
                $href = $this->urls->path($fallbackRouteName, $params, $query);
            } else {
                $href = $locale === $this->defaultLocale ? '/' : '/' . rawurlencode($locale);
            }

            $switcherOptions[] = new LanguageSwitchOption(
                locale: $locale,
                label: $this->localeLabels[$key] ?? $locale,
                href: $href,
                active: $key === $activeKey,
                translated: $isPublished,
            );
        }

        return new LocaleMetadata(
            locale: $canonicalActive,
            direction: $this->localeDirections[$activeKey] ?? 'ltr',
            canonicalUrl: $canonicalUrl,
            hreflangLinks: $hreflangLinks,
            switcherOptions: $switcherOptions,
        );
    }
}
