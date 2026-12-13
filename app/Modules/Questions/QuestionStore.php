<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Content\ContentBlock;

/**
 * Persistence for the parts of a question that live beside the content node.
 *
 * The node itself (identity, thread place, status, visibility) is written by `ContentNodeService`;
 * this store owns the title, the slug and the revision history.
 */
interface QuestionStore
{
    public function slugExists(string $locale, string $slug, ?string $exceptNodeId = null): bool;

    public function saveTitleAndSlug(string $nodeId, string $title, string $slug): void;

    /**
     * @param list<ContentBlock> $blocks
     *
     * @return string The revision id.
     */
    public function addRevision(string $nodeId, array $blocks, string $editorId): string;

    /**
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    public function latestRevision(string $nodeId): ?array;

    /**
     * A specific revision of a node, or null when it does not belong to that node.
     *
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    public function revision(string $nodeId, string $revisionId): ?array;

    /**
     * @return array{title: string|null, slug: string|null}|null
     */
    public function titleAndSlug(string $nodeId): ?array;
}
