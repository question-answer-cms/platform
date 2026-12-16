<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\UrlGenerator;

/**
 * Generates canonical relative and absolute URLs with ADR 0001 D4 locale prefixes.
 *
 * The default locale is always unprefixed (`/questions/42`); every other installed
 * locale is path-prefixed (`/de/questions/42`). Any locale parameter is validated
 * against the installed allow-list before reaching a URL (SEC-C-07).
 */
final class LocaleUrlGenerator implements UrlGenerator
{
    private const LOCALE_PATTERN = '/^[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,3}$/i';

    private const MAX_LOCALE_LENGTH = 35;

    /**
     * @var array<string, string>
     */
    private readonly array $routes;

    /**
     * Lowercased locale tag => canonical configured locale tag.
     *
     * @var array<string, string>
     */
    private readonly array $localeMap;

    private readonly string $defaultLocale;

    private readonly string $baseUrl;

    /**
     * @param array<string, string> $routes           Map of route name => root-relative path pattern.
     * @param string                $baseUrl          Canonical origin (scheme + host + optional port/base path), no trailing slash.
     * @param list<string>          $availableLocales Installed and enabled locale tags.
     * @param string                $defaultLocale    Site default locale; must be in $availableLocales.
     *
     * @throws InvalidArgumentException When configuration is invalid.
     */
    public function __construct(
        array $routes,
        string $baseUrl,
        array $availableLocales,
        string $defaultLocale,
    ) {
        $normalizedBase = rtrim(trim($baseUrl), '/');

        if ($normalizedBase === '' || preg_match('#^https?://[^\s/]+(?:/[^\s]*)?$#i', $normalizedBase) !== 1) {
            throw new InvalidArgumentException(sprintf('Base URL must be an http(s) origin, got "%s".', $baseUrl));
        }

        if ($availableLocales === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $localeMap = [];

        foreach ($availableLocales as $tag) {
            $trimmed = trim($tag);

            if ($trimmed === '' || strlen($trimmed) > self::MAX_LOCALE_LENGTH || preg_match(self::LOCALE_PATTERN, $trimmed) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid locale tag "%s".', $tag));
            }

            $localeMap[strtolower($trimmed)] = $trimmed;
        }

        $defaultKey = strtolower(trim($defaultLocale));

        if (!isset($localeMap[$defaultKey])) {
            throw new InvalidArgumentException(sprintf(
                'Default locale "%s" is not in the available locales list.',
                $defaultLocale
            ));
        }

        $normalizedRoutes = [];

        foreach ($routes as $name => $pattern) {
            if ($name === '' || $pattern === '' || $pattern[0] !== '/') {
                throw new InvalidArgumentException(sprintf('Invalid route definition for "%s".', $name));
            }

            $normalizedRoutes[$name] = $pattern === '/' ? '/' : rtrim($pattern, '/');
        }

        $this->routes = $normalizedRoutes;
        $this->baseUrl = $normalizedBase;
        $this->localeMap = $localeMap;
        $this->defaultLocale = $localeMap[$defaultKey];
    }

    public function path(string $routeName, array $parameters = [], array $query = []): string
    {
        if (!isset($this->routes[$routeName])) {
            throw new InvalidArgumentException(sprintf('Unknown route "%s".', $routeName));
        }

        $pattern = $this->routes[$routeName];
        $locale = $this->defaultLocale;

        if (array_key_exists('locale', $parameters)) {
            $rawLocale = (string) $parameters['locale'];
            $locale = $this->resolveLocale($rawLocale);
            unset($parameters['locale']);
        }

        $resolvedPath = $this->interpolate($routeName, $pattern, $parameters);

        if (strtolower($locale) !== strtolower($this->defaultLocale)) {
            $resolvedPath = $resolvedPath === '/'
                ? '/' . rawurlencode($locale)
                : '/' . rawurlencode($locale) . $resolvedPath;
        }

        $queryString = $this->buildQuery($query);

        return $queryString === '' ? $resolvedPath : $resolvedPath . '?' . $queryString;
    }

    public function absolute(string $routeName, array $parameters = [], array $query = []): string
    {
        return $this->baseUrl . $this->path($routeName, $parameters, $query);
    }

    private function resolveLocale(string $candidate): string
    {
        $trimmed = trim($candidate);

        if ($trimmed === '' || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Locale parameter contains invalid characters.');
        }

        $key = strtolower(str_replace('_', '-', $trimmed));

        if (!isset($this->localeMap[$key])) {
            throw new InvalidArgumentException(sprintf('Locale "%s" is not installed or enabled.', $candidate));
        }

        return $this->localeMap[$key];
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function interpolate(string $routeName, string $pattern, array $parameters): string
    {
        $result = preg_replace_callback(
            '/\{([A-Za-z_]\w*)(?::[a-z]+)?\}/',
            static function (array $matches) use ($routeName, $parameters): string {
                $name = $matches[1];

                if (!array_key_exists($name, $parameters)) {
                    throw new InvalidArgumentException(sprintf(
                        'Route "%s" requires parameter "%s".',
                        $routeName,
                        $name
                    ));
                }

                $value = (string) $parameters[$name];

                if ($value === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                    throw new InvalidArgumentException(sprintf(
                        'Route "%s" received an invalid value for parameter "%s".',
                        $routeName,
                        $name
                    ));
                }

                return rawurlencode($value);
            },
            $pattern
        );

        return $result ?? $pattern;
    }

    /**
     * @param array<string, string|int> $query
     */
    private function buildQuery(array $query): string
    {
        if ($query === []) {
            return '';
        }

        $clean = [];

        foreach ($query as $key => $value) {
            if ($key === '' || preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
                throw new InvalidArgumentException('Query parameter name contains invalid characters.');
            }

            $stringValue = (string) $value;

            if (preg_match('/[\x00-\x1f\x7f]/', $stringValue) === 1) {
                throw new InvalidArgumentException(sprintf('Query parameter "%s" contains control characters.', $key));
            }

            $clean[$key] = $stringValue;
        }

        return http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
    }
}
