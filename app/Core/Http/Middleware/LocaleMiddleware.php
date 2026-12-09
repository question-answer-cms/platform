<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http\Middleware;

use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Localization\LocaleResolver;
use QuestionAnswer\Contracts\Localization\Translator;

/**
 * Binds the request's locale and a locale-bound translator, and answers `Content-Language`.
 *
 * Two shapes of request are supported, and the order between them is fixed:
 *
 * 1. **A locale prefix** (`/de/questions`). The prefix is authoritative — it is the URL the
 *    visitor chose, and it must survive being shared or bookmarked regardless of the browser's
 *    `Accept-Language`. The prefix is stripped before the request continues, so the route table
 *    holds one entry per path rather than one per locale.
 * 2. **No prefix** — the locale comes from an explicit `?locale=` value, then `Accept-Language`,
 *    then the site default, through the `LocaleResolver` from I18N-002.
 *
 * A prefix that *looks* like a locale but is not installed returns **404**. Falling back to the
 * default would serve `/fr/questions` as English under a French URL, which is worse than a
 * missing page: it silently breaks the promise the prefix makes.
 *
 * Only language-shaped first segments are considered prefixes — two letters, optionally with a
 * region. `/api`, `/admin` and `/mcp` are three letters or more and pass through untouched,
 * which a test pins.
 */
final class LocaleMiddleware implements Middleware
{
    public const ATTRIBUTE_LOCALE = 'locale';

    public const ATTRIBUTE_TRANSLATOR = 'translator';

    /**
     * Two-letter language, optionally followed by a region in either separator style.
     */
    private const PREFIX_PATTERN = '/^[a-z]{2}(?:[-_][a-z0-9]{2,8})?$/i';

    /**
     * @param list<string> $available Installed and enabled locales.
     */
    public function __construct(
        private readonly LocaleResolver $resolver,
        private readonly Translator $translator,
        private readonly array $available,
        private readonly string $defaultLocale,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $prefix = $this->splitPrefix($request->path);

        if ($prefix['kind'] === 'unknown') {
            return $this->notFound($this->defaultLocale);
        }

        $locale = $prefix['locale'] ?? $this->resolveWithoutPrefix($request);

        $bound = $this->bind($request, $locale, $prefix['path']);

        $response = $next($bound);

        return $response
            ->withHeader('Content-Language', $locale)
            ->withHeader('Vary', 'Accept-Language');
    }

    private function resolveWithoutPrefix(Request $request): string
    {
        $explicit = $request->query['locale'] ?? null;

        return $this->resolver->resolve(
            is_string($explicit) ? $explicit : null,
            $request->header('Accept-Language'),
            $this->available,
            $this->defaultLocale,
        );
    }

    /**
     * Return the request with the locale and translator bound, and the prefix stripped from the path.
     */
    private function bind(Request $request, string $locale, string $path): Request
    {
        $attributes = $request->attributes;
        $attributes[self::ATTRIBUTE_LOCALE] = $locale;
        $attributes[self::ATTRIBUTE_TRANSLATOR] = $this->translator->withLocale($locale);

        return new Request(
            method: $request->method,
            path: $path,
            query: $request->query,
            headers: $request->headers,
            cookies: $request->cookies,
            body: $request->body,
            attributes: $attributes,
            scheme: $request->scheme,
            host: $request->host,
            clientIp: $request->clientIp,
        );
    }

    /**
     * @return array{kind: 'none'|'known'|'unknown', locale?: string, path: string}
     */
    private function splitPrefix(string $path): array
    {
        $trimmed = ltrim($path, '/');

        if ($trimmed === '') {
            return ['kind' => 'none', 'path' => '/'];
        }

        $segments = explode('/', $trimmed, 2);
        $first = $segments[0];

        if (preg_match(self::PREFIX_PATTERN, $first) !== 1) {
            return ['kind' => 'none', 'path' => $path];
        }

        $matched = $this->match($first);

        if ($matched === null) {
            return ['kind' => 'unknown', 'path' => $path];
        }

        $remainder = $segments[1] ?? '';

        return [
            'kind' => 'known',
            'locale' => $matched,
            'path' => $remainder === '' ? '/' : '/' . rtrim($remainder, '/'),
        ];
    }

    /**
     * Exact match first, then language-only: `/de` may address an installed `de-DE`.
     */
    private function match(string $segment): ?string
    {
        $needle = strtolower(str_replace('_', '-', $segment));

        foreach ($this->available as $locale) {
            if (strtolower($locale) === $needle) {
                return $locale;
            }
        }

        if (str_contains($needle, '-')) {
            return null;
        }

        foreach ($this->available as $locale) {
            if (str_starts_with(strtolower($locale), $needle . '-')) {
                return $locale;
            }
        }

        return null;
    }

    private function notFound(string $locale): Response
    {
        $translator = $this->translator->withLocale($locale);
        $body = $translator->has('error.not_found') ? $translator->translate('error.not_found') : 'Not Found';

        return new Response(404, $body, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Language' => $locale,
            'Vary' => 'Accept-Language',
        ]);
    }
}
