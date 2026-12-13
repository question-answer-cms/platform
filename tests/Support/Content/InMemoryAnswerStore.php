<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Modules\Questions\AnswerStore;

/**
 * In-memory answers and counters, mirroring the SQL store's arithmetic.
 */
final class InMemoryAnswerStore implements AnswerStore
{
    /**
     * @var array<string, list<array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}>>
     */
    private array $revisions = [];

    /**
     * @var array<string, int>
     */
    private array $counts = [];

    private int $nextRevision = 1;

    public function addRevision(string $answerId, array $blocks, string $editorId): string
    {
        $id = 'rev-' . $this->nextRevision++;

        $this->revisions[$answerId][] = [
            'id' => $id,
            'blocks' => array_map(
                static fn (ContentBlock $block): array => ['type' => $block->type, 'data' => $block->data],
                $blocks
            ),
        ];

        return $id;
    }

    public function latestRevision(string $answerId): ?array
    {
        $revisions = $this->revisions[$answerId] ?? [];

        return $revisions === [] ? null : $revisions[count($revisions) - 1];
    }

    public function incrementAnswerCount(string $questionId): void
    {
        $this->counts[$questionId] = ($this->counts[$questionId] ?? 0) + 1;
    }

    public function decrementAnswerCount(string $questionId): void
    {
        // The SQL guards with "answer_count > 0"; the double must too, or it proves a different thing.
        $this->counts[$questionId] = max(0, ($this->counts[$questionId] ?? 0) - 1);
    }

    public function answerCount(string $questionId): int
    {
        return $this->counts[$questionId] ?? 0;
    }
}
