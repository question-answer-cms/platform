<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Rendering;

use QuestionAnswer\Contracts\Rendering\Escaper;

/**
 * Sink-specific escaping. Each method encodes for exactly one context and never throws.
 *
 * The distinctions here are the security control, not a style preference:
 *
 * - `html()` is for HTML text; quoting both quote characters is what stops an attribute
 *   breakout when the same value is later moved into markup.
 * - `attr()` is for a quoted attribute. It does not encode URLs, because an attribute
 *   value is not a URL.
 * - `url()` **allow-lists** rather than encodes. Escaping a `javascript:` URL still
 *   yields a working `javascript:` URL, so the scheme has to be refused outright. It
 *   returns an empty string for anything not allowed, which degrades a link instead of
 *   executing it.
 * - `jsonLd()` must keep `<`, `>`, `&`, `'` and `"` as JSON escapes so a value can never
 *   close the surrounding `<script>` element.
 */
final class ContextualEscaper implements Escaper
{
    private const FLAGS = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

    public function html(string $value): string
    {
        return htmlspecialchars($value, self::FLAGS, 'UTF-8');
    }

    public function attr(string $value): string
    {
        return htmlspecialchars($value, self::FLAGS, 'UTF-8');
    }

    public function url(string $value): string
    {
        // Control characters and whitespace are stripped first: "java\tscript:" and
        // " javascript:" are the classic ways to smuggle a scheme past a naive check.
        $candidate = preg_replace('/[\x00-\x20\x7f]+/', '', $value) ?? '';

        if ($candidate === '') {
            return '';
        }

        // A root-relative path is safe, but "//evil.example" is protocol-relative and is not.
        if (str_starts_with($candidate, '/')) {
            return str_starts_with($candidate, '//') ? '' : $this->attr($candidate);
        }

        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));

        if (in_array($scheme, ['http', 'https', 'mailto'], true)) {
            return $this->attr($candidate);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $graph
     */
    public function jsonLd(array $graph): string
    {
        $json = json_encode(
            $graph,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
        );

        // An encoding failure must not become an empty script that hides the bug.
        return $json === false ? '{}' : $json;
    }
}
