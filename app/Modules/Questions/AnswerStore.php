<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Content\ContentBlock;

/**
 * Persistence for answers and the question's answer counter.
 *
 * The counter is part of this interface because it must move **in the same transaction** as the node:
 * a separate "recount" job would leave a window where a question shows a count that does not match its
 * answers, and the window is longer than it sounds on a busy site.
 */
interface AnswerStore
{
    /**
     * @param list<ContentBlock> $blocks
     *
     * @return string The revision id.
     */
    public function addRevision(string $answerId, array $blocks, string $editorId): string;

    /**
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    public function latestRevision(string $answerId): ?array;

    public function incrementAnswerCount(string $questionId): void;

    /**
     * Decrement without going negative: the SQL only subtracts when the count is above zero.
     */
    public function decrementAnswerCount(string $questionId): void;

    public function answerCount(string $questionId): int;
}
