<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Generates a curated, bounded `/llms.txt` v2 index for agents (SEO-007, ADR 0002 D8).
 *
 * Format (llmstxt.org v2):
 * - `# Site Name`
 * - `> Summary`
 * - `## Section` with `- [Title](https://...): description`
 * - Optional `## Optional` section
 *
 * Every link is validated against the `http`/`https` allow-list and verified via the
 * caller-provided link resolver so broken links fail closed before publication.
 */
final class LlmsTxtGenerator
{
    public const DEFAULT_MAX_BYTES = 65536;

    /**
     * @var (callable(string): bool)|null
     */
    private $linkResolver;

    /**
     * @param (callable(string): bool)|null $linkResolver Optional verifier confirming every link resolves.
     *
     * @throws InvalidArgumentException When $maxBytes is not positive.
     */
    public function __construct(
        ?callable $linkResolver = null,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
        if ($this->maxBytes < 128) {
            throw new InvalidArgumentException('llms.txt maxBytes must be at least 128.');
        }

        $this->linkResolver = $linkResolver;
    }

    /**
     * @param array<string, list<LlmsTxtEntry>> $sections
     * @param list<LlmsTxtEntry>                $optionalEntries
     *
     * @throws InvalidArgumentException When a link is invalid/unresolvable or output exceeds $maxBytes.
     */
    public function render(
        string $siteName,
        string $summary,
        array $sections,
        array $optionalEntries = [],
    ): string {
        $cleanSite = MarkdownDocumentRenderer::sanitizeInline($siteName);
        $cleanSummary = MarkdownDocumentRenderer::sanitizeInline($summary);

        if ($cleanSite === '' || $cleanSummary === '') {
            throw new InvalidArgumentException('llms.txt requires a non-empty site name and summary.');
        }

        $lines = [
            '# ' . $cleanSite,
            '',
            '> ' . $cleanSummary,
        ];

        foreach ($sections as $sectionTitle => $entries) {
            if ($entries === []) {
                continue;
            }

            $cleanSection = MarkdownDocumentRenderer::sanitizeInline($sectionTitle);

            if ($cleanSection === '') {
                continue;
            }

            $lines[] = '';
            $lines[] = '## ' . $cleanSection;
            $lines[] = '';

            foreach ($entries as $entry) {
                $lines[] = $this->formatEntry($entry);
            }
        }

        if ($optionalEntries !== []) {
            $lines[] = '';
            $lines[] = '## Optional';
            $lines[] = '';

            foreach ($optionalEntries as $entry) {
                $lines[] = $this->formatEntry($entry);
            }
        }

        $output = implode("\n", $lines) . "\n";

        if (strlen($output) > $this->maxBytes) {
            throw new InvalidArgumentException(sprintf(
                'Generated llms.txt (%d bytes) exceeds maximum allowed size (%d bytes).',
                strlen($output),
                $this->maxBytes
            ));
        }

        return $output;
    }

    /**
     * @param array<string, list<LlmsTxtEntry>> $sections
     * @param list<LlmsTxtEntry>                $optionalEntries
     */
    public function toResponse(
        string $siteName,
        string $summary,
        array $sections,
        array $optionalEntries = [],
    ): Response {
        $body = $this->render($siteName, $summary, $sections, $optionalEntries);

        return new Response(
            status: 200,
            body: $body,
            headers: [
                'Content-Type' => 'text/markdown; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'public, max-age=3600',
            ],
        );
    }

    private function formatEntry(LlmsTxtEntry $entry): string
    {
        $title = MarkdownDocumentRenderer::sanitizeInline($entry->title);

        if ($title === '') {
            throw new InvalidArgumentException('llms.txt entry title must not be empty.');
        }

        $safeUrl = MarkdownDocumentRenderer::sanitizeUrl($entry->url, ['http', 'https']);

        if ($safeUrl === null) {
            throw new InvalidArgumentException(sprintf('llms.txt entry URL "%s" is not a valid http(s) URL.', $entry->url));
        }

        if ($this->linkResolver !== null && !($this->linkResolver)($safeUrl)) {
            throw new InvalidArgumentException(sprintf('llms.txt entry URL "%s" did not resolve.', $safeUrl));
        }

        $escapedTitle = str_replace(['[', ']'], ['\[', '\]'], $title);
        $line = sprintf('- [%s](%s)', $escapedTitle, $safeUrl);

        if ($entry->description !== null) {
            $desc = MarkdownDocumentRenderer::sanitizeInline($entry->description);

            if ($desc !== '') {
                $line .= ': ' . $desc;
            }
        }

        return $line;
    }
}
