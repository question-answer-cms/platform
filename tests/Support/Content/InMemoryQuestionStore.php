<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Modules\Questions\QuestionStore;

/**
 * In-memory question title/slug/revision storage.
 */
final class InMemoryQuestionStore implements QuestionStore
{
    /**
     * @var array<string, array{title: string, slug: string, locale: string}>
     */
    private array $questions = [];

    /**
     * @var array<string, list<array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}>>
     */
    private array $revisions = [];

    private int $nextRevision = 1;

    public function withQuestion(string $nodeId, string $title, string $slug, string $locale = 'en'): void
    {
        $this->questions[$nodeId] = ['title' => $title, 'slug' => $slug, 'locale' => $locale];
    }

    public function slugExists(string $locale, string $slug, ?string $exceptNodeId = null): bool
    {
        foreach ($this->questions as $nodeId => $question) {
            if ($question['locale'] === $locale && $question['slug'] === $slug && $nodeId !== $exceptNodeId) {
                return true;
            }
        }

        return false;
    }

    public function saveTitleAndSlug(string $nodeId, string $title, string $slug): void
    {
        $locale = $this->questions[$nodeId]['locale'] ?? 'en';
        $this->questions[$nodeId] = ['title' => $title, 'slug' => $slug, 'locale' => $locale];
    }

    public function addRevision(string $nodeId, array $blocks, string $editorId): string
    {
        $id = 'rev-' . $this->nextRevision++;

        $this->revisions[$nodeId][] = [
            'id' => $id,
            'blocks' => array_map(
                static fn (ContentBlock $block): array => ['type' => $block->type, 'data' => $block->data],
                $blocks
            ),
        ];

        return $id;
    }

    public function latestRevision(string $nodeId): ?array
    {
        $revisions = $this->revisions[$nodeId] ?? [];

        return $revisions === [] ? null : $revisions[count($revisions) - 1];
    }

    public function revision(string $nodeId, string $revisionId): ?array
    {
        foreach ($this->revisions[$nodeId] ?? [] as $revision) {
            if ($revision['id'] === $revisionId) {
                return $revision;
            }
        }

        return null;
    }
    public function titleAndSlug(string $nodeId): ?array
    {
        if (!isset($this->questions[$nodeId])) {
            return null;
        }

        return ['title' => $this->questions[$nodeId]['title'], 'slug' => $this->questions[$nodeId]['slug']];
    }

    public function revisionCount(string $nodeId): int
    {
        return count($this->revisions[$nodeId] ?? []);
    }

    public function slugOf(string $nodeId): ?string
    {
        return $this->questions[$nodeId]['slug'] ?? null;
    }
}
