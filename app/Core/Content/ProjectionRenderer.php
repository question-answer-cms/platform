<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Content;

use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Content\ReadProjection;
use RuntimeException;

/**
 * Renders one projection for every surface, with no I/O and no queries.
 *
 * Every renderer reads the same `DocumentModel`, so the Markdown, JSON-LD, feed and sitemap cannot
 * drift from the HTML — the failure this design exists to prevent. All text is escaped per output
 * context: HTML entities for HTML, `\`-escaped for Markdown, JSON for JSON-LD, and XML entities for the
 * two XML surfaces.
 */
final class ProjectionRenderer
{
    public function render(ReadProjection $projection, Representation $representation): string
    {
        return match ($representation) {
            Representation::Html => $this->html($projection),
            Representation::Markdown => $this->markdown($projection),
            Representation::JsonLd => $this->jsonLd($projection),
            Representation::Feed => $this->feed($projection),
            Representation::Sitemap => $this->sitemap($projection),
        };
    }

    private function html(ReadProjection $projection): string
    {
        $document = $projection->document;
        $parts = [
            '<article lang="' . $this->escape($document->locale) . '">',
            '<h1>' . $this->escape($document->title) . '</h1>',
        ];

        foreach ($document->blocks as $block) {
            $parts[] = $this->htmlBlock($block);
        }

        if ($document->sources !== []) {
            $parts[] = '<ul class="sources">';

            foreach ($document->sources as $source) {
                $parts[] = '<li><a href="' . $this->escape($source) . '" rel="nofollow noopener">'
                    . $this->escape($source) . '</a></li>';
            }

            $parts[] = '</ul>';
        }

        $parts[] = '</article>';

        return implode("\n", $parts);
    }

    private function htmlBlock(ContentBlock $block): string
    {
        $text = $this->escape($this->blockText($block));

        return match ($block->type) {
            'heading' => '<h2>' . $text . '</h2>',
            'code' => '<pre><code>' . $text . '</code></pre>',
            'quote' => '<blockquote>' . $text . '</blockquote>',
            'list' => '<ul>' . implode('', array_map(
                static fn (string $item): string => '<li>' . htmlspecialchars($item, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>',
                $this->listItems($block)
            )) . '</ul>',
            default => '<p>' . $text . '</p>',
        };
    }

    private function markdown(ReadProjection $projection): string
    {
        $document = $projection->document;
        $lines = ['# ' . $this->markdownText($document->title), ''];

        foreach ($document->blocks as $block) {
            $text = $this->markdownText($this->blockText($block));

            $lines[] = match ($block->type) {
                'heading' => '## ' . $text,
                'code' => "```\n" . $text . "\n```",
                'quote' => '> ' . $text,
                'list' => implode("\n", array_map(
                    fn (string $item): string => '- ' . $this->markdownText($item),
                    $this->listItems($block)
                )),
                default => $text,
            };

            $lines[] = '';
        }

        if ($document->sources !== []) {
            $lines[] = '## Sources';

            foreach ($document->sources as $source) {
                $lines[] = '- <' . $source . '>';
            }
        }

        return rtrim(implode("\n", $lines)) . "\n";
    }

    private function jsonLd(ReadProjection $projection): string
    {
        $document = $projection->document;

        $payload = [
            '@context' => 'https://schema.org',
            '@type' => 'Question',
            'name' => $document->title,
            'inLanguage' => $document->locale,
            'dateModified' => $document->updatedAt,
            'author' => ['@type' => 'Person', 'name' => $document->authorName],
            'text' => $this->blockTexts($document->blocks),
            'url' => $this->url($projection),
            'sameAs' => $document->sources,
        ];

        if (isset($projection->metadata['acceptedAnswerId'])) {
            $payload['acceptedAnswer'] = [
                '@type' => 'Answer',
                'identifier' => (string) $projection->metadata['acceptedAnswerId'],
            ];
        }

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function feed(ReadProjection $projection): string
    {
        $document = $projection->document;
        $url = $this->url($projection);

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="' . $this->escape($document->locale) . '">' . "\n"
            . '  <title>' . $this->escape($document->title) . '</title>' . "\n"
            . '  <id>' . $this->escape($url) . '</id>' . "\n"
            . '  <updated>' . $this->escape($document->updatedAt) . '</updated>' . "\n"
            . '  <entry>' . "\n"
            . '    <title>' . $this->escape($document->title) . '</title>' . "\n"
            . '    <id>' . $this->escape($url) . '</id>' . "\n"
            . '    <updated>' . $this->escape($document->updatedAt) . '</updated>' . "\n"
            . '    <author><name>' . $this->escape($document->authorName) . '</name></author>' . "\n"
            . '    <summary>' . $this->escape($this->blockTexts($document->blocks)) . '</summary>' . "\n"
            . '  </entry>' . "\n"
            . '</feed>' . "\n";
    }

    private function sitemap(ReadProjection $projection): string
    {
        $document = $projection->document;

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . '  <url>' . "\n"
            . '    <loc>' . $this->escape($this->url($projection)) . '</loc>' . "\n"
            . '    <lastmod>' . $this->escape($document->updatedAt) . '</lastmod>' . "\n"
            . '  </url>' . "\n"
            . '</urlset>' . "\n";
    }

    private function url(ReadProjection $projection): string
    {
        $document = $projection->document;
        $base = isset($projection->metadata['baseUrl']) && is_string($projection->metadata['baseUrl'])
            ? rtrim($projection->metadata['baseUrl'], '/')
            : '';

        return $base . '/' . $document->locale . '/' . $document->resourceType . '/' . $document->slug;
    }

    /**
     * @param list<ContentBlock> $blocks
     */
    private function blockTexts(array $blocks): string
    {
        $texts = [];

        foreach ($blocks as $block) {
            $texts[] = $this->blockText($block);
        }

        return implode("\n\n", $texts);
    }

    private function blockText(ContentBlock $block): string
    {
        $value = $block->data['text'] ?? $block->data['content'] ?? '';

        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            return implode(' ', array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value));
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function listItems(ContentBlock $block): array
    {
        $items = $block->data['items'] ?? [];

        if (!is_array($items)) {
            return [];
        }

        $out = [];

        foreach ($items as $item) {
            if (is_scalar($item)) {
                $out[] = (string) $item;
            }
        }

        return $out;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Markdown has no escaping mechanism as such; the characters that would change structure are
     * backslash-escaped, so a title containing `#` does not become a heading.
     */
    private function markdownText(string $value): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!>])/', '\\\\$1', $value);
    }
}
