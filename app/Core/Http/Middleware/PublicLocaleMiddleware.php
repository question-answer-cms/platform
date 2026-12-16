<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http\Middleware;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Localization\LocaleResolver;
use QuestionAnswer\Contracts\Localization\Translator;

/**
 * Enforces ADR 0001 D4 public URL locale routing on cacheable web pages (I18N-006).
 *
 * Rules enforced:
 * 1. The default locale is strictly unprefixed (`/`, `/questions`, `/questions/42`).
 *    Requesting the default locale with a prefix (`/en`, `/en/questions`) returns 404
 *    without redirect so duplicate canonical URLs cannot exist.
 * 2. Every other installed locale is path-prefixed (`/de/questions`, `/de-DE/questions`).
 *    The prefix is validated against the allow-list (SEC-C-07) and stripped before
 *    dispatching so the route table stays single-entry.
 * 3. Unknown or disabled locale-shaped prefixes (`/fr/questions`, `/xx`) return 404
 *    without redirect and without invoking downstream handlers.
 * 4. Public pages never redirect on `Accept-Language`, never switch the active locale
 *    of an unprefixed URL based on `Accept-Language`, and never emit `Vary: Accept-Language`
 *    on cacheable HTML. `Accept-Language` only populates the optional `suggested_locale`
 *    request attribute for a dismissible banner.
 */
final class PublicLocaleMiddleware implements Middleware
{
    public const ATTRIBUTE_LOCALE = 'locale';

    public const ATTRIBUTE_LOCALE_PREFIX = 'locale_prefix';

    public const ATTRIBUTE_ORIGINAL_PATH = 'original_path';

    public const ATTRIBUTE_SUGGESTED_LOCALE = 'suggested_locale';

    public const ATTRIBUTE_TRANSLATOR = 'translator';

    /**
     * Two-letter language tag, optionally with script/region subtags.
     * Three-letter non-locale paths such as `/api`, `/mcp`, `/faq` pass through untouched.
     */
    private const PREFIX_PATTERN = '/^[a-z]{2}(?:[-_][a-z0-9]{2,8}){0,2}$/i';

    /**
     * Lowercased tag => canonical configured tag.
     *
     * @var array<string, string>
     */
    private readonly array $availableMap;

    private readonly string $defaultLocale;

    /**
     * @param list<string> $available Installed and enabled locales.
     *
     * @throws InvalidArgumentException When $available is empty or $defaultLocale is not in $available.
     */
    public function __construct(
        private readonly LocaleResolver $resolver,
        private readonly Translator $translator,
        private readonly array $available,
        string $defaultLocale,
    ) {
        if ($this->available === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $map = [];

        foreach ($this->available as $tag) {
            $trimmed = trim($tag);

            if ($trimmed !== '') {
                $map[strtolower($trimmed)] = $trimmed;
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
        $this->defaultLocale = $map[$defaultKey];
    }

    public function process(Request $request, callable $next): Response
    {
        $split = $this->splitPrefix($request->path);

        if ($split['kind'] === 'unknown' || $split['kind'] === 'default_prefixed') {
            return $this->notFound();
        }

        $locale = $split['locale'] ?? $this->defaultLocale;
        $prefix = $split['kind'] === 'known' ? '/' . $locale : '';
        $suggested = $this->suggestLocale($request->header('Accept-Language'), $locale);

        $bound = $this->bind($request, $locale, $prefix, $split['path'], $suggested);

        $response = $next($bound);

        return $response->withHeader('Content-Language', $locale);
    }

    private function suggestLocale(?string $acceptLanguage, string $activeLocale): ?string
    {
        if ($acceptLanguage === null || trim($acceptLanguage) === '') {
            return null;
        }

        $preferred = $this->resolver->resolve(null, $acceptLanguage, $this->available, $this->defaultLocale);

        return strtolower($preferred) !== strtolower($activeLocale) ? $preferred : null;
    }

    private function bind(
        Request $request,
        string $locale,
        string $prefix,
        string $strippedPath,
        ?string $suggestedLocale,
    ): Request {
        $attributes = $request->attributes;
        $attributes[self::ATTRIBUTE_LOCALE] = $locale;
        $attributes[self::ATTRIBUTE_LOCALE_PREFIX] = $prefix;
        $attributes[self::ATTRIBUTE_ORIGINAL_PATH] = $request->path;
        $attributes[self::ATTRIBUTE_SUGGESTED_LOCALE] = $suggestedLocale;
        $attributes[self::ATTRIBUTE_TRANSLATOR] = $this->translator->withLocale($locale);

        return new Request(
            method: $request->method,
            path: $strippedPath,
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
     * @return array{kind: 'none'|'known'|'unknown'|'default_prefixed', locale?: string, path: string}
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

        $needle = strtolower(str_replace('_', '-', $first));

        if (!isset($this->availableMap[$needle])) {
            return ['kind' => 'unknown', 'path' => $path];
        }

        $matched = $this->availableMap[$needle];

        if (strtolower($matched) === strtolower($this->defaultLocale)) {
            return ['kind' => 'default_prefixed', 'path' => $path];
        }

        $remainder = $segments[1] ?? '';

        return [
            'kind' => 'known',
            'locale' => $matched,
            'path' => $remainder === '' ? '/' : '/' . rtrim($remainder, '/'),
        ];
    }

    private function notFound(): Response
    {
        $translator = $this->translator->withLocale($this->defaultLocale);
        $body = $translator->has('error.not_found') ? $translator->translate('error.not_found') : 'Not Found';

        return new Response(404, $body, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Language' => $this->defaultLocale,
            'Cache-Control' => 'no-store',
        ]);
    }
}
