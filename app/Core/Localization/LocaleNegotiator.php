<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Localization;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Localization\LocaleResolver;

/**
 * Chooses a locale from explicit input, a user preference, the header, then the default.
 *
 * The order is fixed and each step is bounded, because the header is attacker-controlled:
 *
 * 1. **Explicit locale** — a real choice (a `?locale=de` flag or a stored user preference)
 *    beats anything inferred. An unknown value falls through rather than erroring, so a
 *    stale bookmark to a disabled locale still renders the site.
 * 2. **`Accept-Language`** — parsed, never echoed. It is rejected wholesale when it carries
 *    control characters or exceeds the length bound, and each malformed range is skipped
 *    rather than thrown, so a hostile header degrades to the default instead of a 500.
 * 3. **Default** — always in the allow-list, guaranteed by construction.
 *
 * Wildcards are ignored: `Accept-Language: *` states no preference, and treating it as
 * "anything" is how a site ends up rendering a locale the visitor never asked for.
 *
 * Matching is exact tag first, then language-only (`pt-BR` → `pt`), and never anything
 * broader — a request for `pt` must not silently serve `pt-BR` content as if it were `pt`.
 */
final class LocaleNegotiator implements LocaleResolver
{
    private const TAG_PATTERN = '/^[A-Za-z]{2,3}(?:-[A-Za-z]{4})?(?:-(?:[A-Za-z]{2}|[0-9]{3}))?$/';

    private const MAX_TAG_LENGTH = 35;

    public function __construct(
        private readonly int $maxRanges = 20,
        private readonly int $maxHeaderLength = 1024,
    ) {
        if ($this->maxRanges < 1) {
            throw new InvalidArgumentException('At least one Accept-Language range must be allowed.');
        }

        if ($this->maxHeaderLength < 1) {
            throw new InvalidArgumentException('The Accept-Language length bound must be positive.');
        }
    }

    public function resolve(
        ?string $explicitLocale,
        ?string $acceptLanguage,
        array $available,
        string $default,
    ): string {
        $map = $this->index($available, $default);

        $explicit = $this->match($explicitLocale, $map);

        if ($explicit !== null) {
            return $explicit;
        }

        foreach ($this->parseHeader($acceptLanguage) as $range) {
            $matched = $this->match($range, $map);

            if ($matched !== null) {
                return $matched;
            }
        }

        return $map[strtolower(trim($default))];
    }

    public function fallbackChain(string $locale, array $available, string $default): array
    {
        $map = $this->index($available, $default);
        $chain = [];

        $normalized = $this->normalize($locale);

        if ($normalized !== null) {
            if (isset($map[$normalized])) {
                $chain[] = $map[$normalized];
            }

            $language = $this->languageOnly($normalized);

            if ($language !== null && isset($map[$language]) && !in_array($map[$language], $chain, true)) {
                $chain[] = $map[$language];
            }
        }

        $fallback = $map[strtolower(trim($default))];

        if (!in_array($fallback, $chain, true)) {
            $chain[] = $fallback;
        }

        return $chain;
    }

    /**
     * Lowercased tag to the spelling the configuration uses, so matches return the
     * configured form rather than whatever the header happened to send.
     *
     * @param list<string> $available
     *
     * @return array<string, string>
     */
    private function index(array $available, string $default): array
    {
        if ($available === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $map = [];

        foreach ($available as $tag) {
            $normalized = $this->normalize($tag);

            if ($normalized !== null) {
                $map[$normalized] ??= trim($tag);
            }
        }

        if (!isset($map[strtolower(trim($default))])) {
            throw new InvalidArgumentException(sprintf(
                'The default locale "%s" is not in the available list.',
                $default
            ));
        }

        return $map;
    }

    /**
     * Exact match, then language-only. Never broadens beyond that.
     *
     * @param array<string, string> $map
     */
    private function match(?string $candidate, array $map): ?string
    {
        $normalized = $this->normalize($candidate);

        if ($normalized === null) {
            return null;
        }

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        $language = $this->languageOnly($normalized);

        return $language !== null && isset($map[$language]) ? $map[$language] : null;
    }

    /**
     * @return list<string> Accepted ranges, highest quality first.
     */
    private function parseHeader(?string $header): array
    {
        if ($header === null || $header === '') {
            return [];
        }

        // Oversized and control-bearing headers are dropped whole: a header that has to be
        // rejected is not partially trusted.
        if (strlen($header) > $this->maxHeaderLength) {
            return [];
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $header) === 1) {
            return [];
        }

        $entries = [];

        foreach (explode(',', $header) as $position => $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            $segments = explode(';', $part, 2);
            $tag = trim($segments[0]);

            if ($tag === '*' || $this->normalize($tag) === null) {
                continue;
            }

            $quality = $this->quality($segments[1] ?? '');

            if ($quality <= 0.0) {
                continue;
            }

            $entries[] = ['tag' => $tag, 'quality' => $quality, 'position' => $position];

            if (count($entries) >= $this->maxRanges) {
                break;
            }
        }

        usort(
            $entries,
            static fn (array $a, array $b): int => $b['quality'] <=> $a['quality']
                ?: $a['position'] <=> $b['position']
        );

        return array_column($entries, 'tag');
    }

    private function quality(string $parameters): float
    {
        if (preg_match('/;\s*q\s*=\s*([0-9]*\.?[0-9]+)/i', ';' . $parameters, $matches) !== 1) {
            return 1.0;
        }

        return max(0.0, min(1.0, (float) $matches[1]));
    }

    private function normalize(?string $tag): ?string
    {
        if ($tag === null) {
            return null;
        }

        $trimmed = trim($tag);

        if ($trimmed === '' || strlen($trimmed) > self::MAX_TAG_LENGTH) {
            return null;
        }

        if (preg_match(self::TAG_PATTERN, $trimmed) !== 1) {
            return null;
        }

        return strtolower($trimmed);
    }

    private function languageOnly(string $normalizedTag): ?string
    {
        $language = explode('-', $normalizedTag, 2)[0];

        return $language !== $normalizedTag && $language !== '' ? $language : null;
    }
}
