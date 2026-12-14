<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Content\ContentBlock;

/**
 * How citations appear in the document and in structured data.
 *
 * Both outputs are produced from the same `Citation` list, so the block a reader sees and the JSON-LD
 * a crawler reads cannot disagree about a source. **An unverified citation is labelled wherever it is
 * shown** — that label is the whole point of the `verified` flag; a flag nobody displays is not a
 * control.
 */
final class CitationRenderer
{
    public const UNVERIFIED_LABEL = 'Unverified source';

    public const BLOCK_TYPE = 'citation';

    /**
     * @param list<Citation> $citations
     *
     * @return list<ContentBlock>
     */
    public function blocks(array $citations): array
    {
        $blocks = [];

        foreach ($citations as $citation) {
            $blocks[] = new ContentBlock(self::BLOCK_TYPE, [
                'url' => $citation->url,
                'title' => $citation->title,
                'accessed' => $citation->accessedAt,
                'verified' => $citation->verified,
                'label' => $this->label($citation),
            ]);
        }

        return $blocks;
    }

    /**
     * @param list<Citation> $citations
     *
     * @return list<array<string, mixed>>
     */
    public function jsonLd(array $citations): array
    {
        $out = [];

        foreach ($citations as $citation) {
            $out[] = [
                '@type' => 'CreativeWork',
                'name' => $citation->title,
                'url' => $citation->url,
                'datePublished' => $citation->accessedAt,
                'creativeWorkStatus' => $citation->verified ? 'verified' : $this->label($citation),
            ];
        }

        return $out;
    }

    public function label(Citation $citation): string
    {
        return $citation->verified ? '' : self::UNVERIFIED_LABEL;
    }
}
