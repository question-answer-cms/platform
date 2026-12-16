<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\DocumentModel;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Seo\MarkdownRepresentation;

/**
 * Deterministic Markdown renderer for agents from the structured DocumentModel (SEO-007, ADR 0002 D1/D8/D9).
 *
 * Guarantees:
 * - Renders directly from `ContentBlock[]` (never scrapes HTML).
 * - Drops raw HTML, restricts links to `http`, `https`, and `mailto`, and strips
 *   Unicode bidi control characters (SEC-C-07).
 * - Refuses draft, private, moderated, and deleted documents fail-closed (SEC-D-04).
 * - Emits YAML front matter matching `docs/SEO.md` and deterministic output for ETag caching.
 * - `.md` responses carry `X-Robots-Tag: noindex, follow` and `Link: <htmlUrl>; rel="canonical"`.
 */
final class MarkdownDocumentRenderer implements MarkdownRepresentation
{
    /**
     * @var list<string>
     */
    private const SUPPORTED_TYPES = ['question', 'answer', 'clarification', 'topic', 'page'];

    /**
     * Unicode bidirectional override/isolate/embedding control characters (SEC-C-07).
     */
    private const BIDI_PATTERN = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200E}\x{200F}\x{061C}]/u';

    /**
     * Lowercased locale => canonical configured locale tag.
     *
     * @var array<string, string>
     */
    private readonly array $availableLocales;

    /**
     * @var callable(string, string, string): ?DocumentModel
     */
    private $documentLoader;

    /**
     * @var callable(DocumentModel): string
     */
    private $canonicalUrlResolver;

    /**
     * @param list<string>                                     $availableLocales     Installed and enabled locales.
     * @param callable(string, string, string): ?DocumentModel $documentLoader       Loads ($type, $id, $locale).
     * @param callable(DocumentModel): string                  $canonicalUrlResolver Resolves absolute HTML canonical URL for a document.
     *
     * @throws InvalidArgumentException When $availableLocales is empty.
     */
    public function __construct(
        array $availableLocales,
        callable $documentLoader,
        callable $canonicalUrlResolver,
        private readonly string $license = 'CC-BY-4.0',
    ) {
        if ($availableLocales === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $map = [];

        foreach ($availableLocales as $tag) {
            $trimmed = trim($tag);

            if ($trimmed !== '') {
                $map[strtolower($trimmed)] = $trimmed;
            }
        }

        if ($map === []) {
            throw new InvalidArgumentException('At least one valid locale must be available.');
        }

        $this->availableLocales = $map;
        $this->documentLoader = $documentLoader;
        $this->canonicalUrlResolver = $canonicalUrlResolver;
    }

    public function render(string $resourceType, string $resourceId, string $locale): string
    {
        $doc = $this->loadPublicDocument($resourceType, $resourceId, $locale);

        return $this->renderDocument($doc);
    }

    /**
     * Render a `.md` HTTP response with `noindex`, `Link` canonical to HTML, `ETag`,
     * and opt-in `Vary: Accept` only when served via content negotiation (ADR 0002 D8/D9).
     */
    public function toResponse(
        string $resourceType,
        string $resourceId,
        string $locale,
        ?string $llmsTxtUrl = null,
        bool $negotiatedViaAccept = false,
    ): Response {
        $doc = $this->loadPublicDocument($resourceType, $resourceId, $locale);
        $canonicalHtmlUrl = $this->resolveSafeCanonicalUrl($doc);
        $markdown = $this->renderDocument($doc);
        $etag = sprintf('"md-%s"', hash('sha256', $doc->revisionHash . "\n" . $markdown));

        $linkHeader = sprintf('<%s>; rel="canonical"', $canonicalHtmlUrl);

        if ($llmsTxtUrl !== null && $llmsTxtUrl !== '') {
            $safeLlms = self::sanitizeUrl($llmsTxtUrl, ['http', 'https']);

            if ($safeLlms !== null) {
                $linkHeader .= sprintf(', <%s>; rel="describedby"', $safeLlms);
            }
        }

        $headers = [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Content-Language' => $doc->locale,
            'ETag' => $etag,
            'X-Robots-Tag' => RobotsDirective::NOINDEX_FOLLOW->toHeaderValue(),
            'Link' => $linkHeader,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($negotiatedViaAccept) {
            $headers['Vary'] = 'Accept';
        }

        return new Response(200, $markdown, $headers);
    }

    private function loadPublicDocument(string $resourceType, string $resourceId, string $locale): DocumentModel
    {
        if (!in_array($resourceType, self::SUPPORTED_TYPES, true)) {
            throw new InvalidArgumentException(sprintf('Unknown resource type "%s".', $resourceType));
        }

        $localeKey = strtolower(trim($locale));

        if (!isset($this->availableLocales[$localeKey])) {
            throw new InvalidArgumentException(sprintf('Locale "%s" is not served.', $locale));
        }

        $canonicalLocale = $this->availableLocales[$localeKey];
        $doc = ($this->documentLoader)($resourceType, $resourceId, $canonicalLocale);

        if ($doc === null || !$doc->visibility->isPublic()) {
            throw new InvalidArgumentException(sprintf(
                'Resource "%s:%s" is not publicly visible in locale "%s".',
                $resourceType,
                $resourceId,
                $canonicalLocale
            ));
        }

        return $doc;
    }

    private function renderDocument(DocumentModel $doc): string
    {
        $title = self::sanitizeInline($doc->title);
        $author = self::sanitizeInline($doc->authorName);
        $canonicalUrl = $this->resolveSafeCanonicalUrl($doc);

        $lines = [
            '---',
            'title: ' . self::yamlScalar($title),
            'url: ' . self::yamlScalar($canonicalUrl),
            'locale: ' . self::yamlScalar($doc->locale),
            'updated: ' . self::yamlScalar($doc->updatedAt),
            'author: ' . self::yamlScalar($author),
            'license: ' . self::yamlScalar($this->license),
            'status: published',
            '---',
            '',
            '# ' . $title,
            '',
            sprintf('> Authored by %s · updated %s', $author, $doc->updatedAt),
        ];

        foreach ($doc->blocks as $block) {
            $rendered = $this->renderBlock($block);

            if ($rendered !== '') {
                $lines[] = '';
                $lines[] = $rendered;
            }
        }

        $safeSources = [];

        foreach ($doc->sources as $sourceUrl) {
            $safe = self::sanitizeUrl($sourceUrl, ['http', 'https', 'mailto']);

            if ($safe !== null) {
                $safeSources[] = $safe;
            }
        }

        if ($safeSources !== []) {
            $lines[] = '';
            $lines[] = '## Sources';
            $lines[] = '';

            foreach ($safeSources as $safe) {
                $lines[] = sprintf('- <%s>', $safe);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function renderBlock(ContentBlock $block): string
    {
        return match ($block->type) {
            'html', 'raw_html' => '',
            'paragraph' => $this->renderParagraph($block->data),
            'heading' => $this->renderHeading($block->data),
            'code' => $this->renderCode($block->data),
            'quote' => $this->renderQuote($block->data),
            'list' => $this->renderList($block->data),
            'table' => $this->renderTable($block->data),
            'link', 'citation' => $this->renderLink($block->data),
            'image' => $this->renderImage($block->data),
            default => $this->renderParagraph($block->data),
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderParagraph(array $data): string
    {
        $text = isset($data['text']) && is_string($data['text']) ? self::sanitizeMultiline($data['text']) : '';

        return $text;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderHeading(array $data): string
    {
        $text = isset($data['text']) && is_string($data['text']) ? self::sanitizeInline($data['text']) : '';

        if ($text === '') {
            return '';
        }

        $level = isset($data['level']) && is_int($data['level']) ? max(2, min(6, $data['level'])) : 2;

        return str_repeat('#', $level) . ' ' . $text;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderCode(array $data): string
    {
        $code = isset($data['code']) && is_string($data['code'])
            ? $data['code']
            : (isset($data['text']) && is_string($data['text']) ? $data['text'] : '');
        $code = self::stripBidiAndControls($code, preserveNewlines: true);
        $language = isset($data['language']) && is_string($data['language'])
            ? (preg_replace('/[^a-zA-Z0-9_+-]/', '', $data['language']) ?? '')
            : '';

        $fence = str_contains($code, '```') ? '~~~~' : '```';

        return $fence . $language . "\n" . rtrim($code, "\n") . "\n" . $fence;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderQuote(array $data): string
    {
        $text = isset($data['text']) && is_string($data['text']) ? self::sanitizeMultiline($data['text']) : '';

        if ($text === '') {
            return '';
        }

        $quoted = array_map(static fn (string $line): string => '> ' . $line, explode("\n", $text));

        return implode("\n", $quoted);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderList(array $data): string
    {
        if (!isset($data['items']) || !is_array($data['items'])) {
            return '';
        }

        $ordered = isset($data['ordered']) && $data['ordered'] === true;
        $lines = [];
        $index = 1;

        foreach ($data['items'] as $item) {
            if (!is_string($item)) {
                continue;
            }

            $clean = self::sanitizeInline($item);

            if ($clean === '') {
                continue;
            }

            $lines[] = $ordered ? sprintf('%d. %s', $index, $clean) : '- ' . $clean;
            $index++;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderTable(array $data): string
    {
        if (!isset($data['headers']) || !is_array($data['headers']) || $data['headers'] === []) {
            return '';
        }

        $headers = [];

        foreach ($data['headers'] as $cell) {
            if (is_string($cell)) {
                $headers[] = str_replace('|', '\|', self::sanitizeInline($cell));
            }
        }

        if ($headers === []) {
            return '';
        }

        $lines = [
            '| ' . implode(' | ', $headers) . ' |',
            '| ' . implode(' | ', array_fill(0, count($headers), '---')) . ' |',
        ];

        if (isset($data['rows']) && is_array($data['rows'])) {
            foreach ($data['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $cells = [];

                foreach ($headers as $colIndex => $_) {
                    $rawCell = $row[$colIndex] ?? '';
                    $cells[] = str_replace('|', '\|', is_string($rawCell) ? self::sanitizeInline($rawCell) : '');
                }

                $lines[] = '| ' . implode(' | ', $cells) . ' |';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderLink(array $data): string
    {
        $label = isset($data['label']) && is_string($data['label'])
            ? self::sanitizeInline($data['label'])
            : (isset($data['text']) && is_string($data['text']) ? self::sanitizeInline($data['text']) : '');
        $rawUrl = isset($data['url']) && is_string($data['url']) ? $data['url'] : '';
        $safeUrl = self::sanitizeUrl($rawUrl, ['http', 'https', 'mailto']);

        if ($safeUrl === null) {
            return $label;
        }

        $display = $label !== '' ? $label : $safeUrl;

        return sprintf('[%s](%s)', str_replace(['[', ']'], ['\[', '\]'], $display), $safeUrl);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderImage(array $data): string
    {
        $alt = isset($data['alt']) && is_string($data['alt']) ? self::sanitizeInline($data['alt']) : '';
        $rawSrc = isset($data['src']) && is_string($data['src']) ? $data['src'] : '';
        $safeSrc = self::sanitizeUrl($rawSrc, ['http', 'https']);

        if ($safeSrc === null) {
            return $alt;
        }

        return sprintf('![%s](%s)', str_replace(['[', ']'], ['\[', '\]'], $alt), $safeSrc);
    }

    private function resolveSafeCanonicalUrl(DocumentModel $doc): string
    {
        $resolved = ($this->canonicalUrlResolver)($doc);
        $safe = self::sanitizeUrl($resolved, ['http', 'https']);

        if ($safe === null) {
            throw new InvalidArgumentException(sprintf('Canonical URL "%s" is invalid.', $resolved));
        }

        return $safe;
    }

    /**
     * @param list<string> $allowedSchemes
     */
    public static function sanitizeUrl(string $url, array $allowedSchemes): ?string
    {
        $clean = self::stripBidiAndControls(trim($url), preserveNewlines: false);

        if ($clean === '' || preg_match('/\s/', $clean) === 1) {
            return null;
        }

        $scheme = parse_url($clean, PHP_URL_SCHEME);

        if (!is_string($scheme) || !in_array(strtolower($scheme), $allowedSchemes, true)) {
            return null;
        }

        return $clean;
    }

    public static function sanitizeInline(string $value): string
    {
        $stripped = strip_tags($value);
        $clean = self::stripBidiAndControls($stripped, preserveNewlines: false);

        return trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
    }

    private static function sanitizeMultiline(string $value): string
    {
        $stripped = strip_tags($value);
        $clean = self::stripBidiAndControls($stripped, preserveNewlines: true);
        $normalized = str_replace(["\r\n", "\r"], "\n", $clean);

        return trim($normalized);
    }

    private static function stripBidiAndControls(string $value, bool $preserveNewlines): string
    {
        $withoutBidi = preg_replace(self::BIDI_PATTERN, '', $value) ?? $value;
        $controlPattern = $preserveNewlines
            ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/'
            : '/[\x00-\x1f\x7f]/';

        return preg_replace($controlPattern, '', $withoutBidi) ?? $withoutBidi;
    }

    private static function yamlScalar(string $value): string
    {
        $clean = self::stripBidiAndControls($value, preserveNewlines: false);

        if ($clean === '' || preg_match('/[:#\[\]{},&*!|>\'"%@`]|^\s|\s$/', $clean) === 1) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $clean) . '"';
        }

        return $clean;
    }
}
