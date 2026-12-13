<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Content\ContentBlock;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Adding, editing and deleting answers.
 *
 * Two rules beyond authorisation:
 *
 * 1. **Only a published question accepts answers.** A draft is not ready, a moderated question is
 *    closed, and a deleted one is gone — in all three cases a new answer would be attached to a thread
 *    nobody can see or find. The refusal is explicit rather than relying on the node rules, because
 *    "an answer may hang beneath a question" is a structural rule, not a lifecycle one.
 * 2. **The counter moves in the same transaction as the node.** A recount job would leave a window in
 *    which the count and the rows disagree, and the decrement is guarded in SQL so a double delete
 *    cannot drive the counter negative.
 */
final class AnswerService
{
    public function __construct(
        private readonly ContentNodeService $nodes,
        private readonly ContentNodeStore $nodeStore,
        private readonly AnswerStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @throws QuestionRejected
     */
    public function create(Actor $actor, string $questionId, AnswerInput $input): ContentNode
    {
        $this->authorizer->authorize($actor, 'answer.create', 'answer');

        $question = $this->requireOpenQuestion($questionId);

        return $this->transactions->run(function () use ($actor, $question, $input): ContentNode {
            $answer = $this->nodes->create(
                type: ContentNodeType::Answer,
                parentId: $question->id,
                authorId: $actor->userId ?? '',
                locale: $question->locale,
                status: 'published',
                visibility: 'public',
                bodyText: $this->plainText($input->blocks),
            );

            $this->store->addRevision($answer->id, $input->blocks, $actor->userId ?? '');
            $this->store->incrementAnswerCount($question->id);

            $this->announce($answer, $question, ['created', 'answers']);

            return $answer;
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function edit(Actor $actor, string $answerId, AnswerInput $input): void
    {
        $this->authorizer->authorize($actor, 'answer.edit', 'answer');

        $answer = $this->requireAnswer($answerId);
        $question = $this->requireOpenQuestion($answer->rootId);

        $this->transactions->run(function () use ($actor, $answer, $input, $question): void {
            $this->store->addRevision($answer->id, $input->blocks, $actor->userId ?? '');

            $this->announce($answer, $question, ['body']);
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function delete(Actor $actor, string $answerId): ContentNode
    {
        $this->authorizer->authorize($actor, 'answer.delete', 'answer');

        $answer = $this->requireAnswer($answerId);

        // Deleting an answer that is already gone must not decrement again: the count would drift.
        if ($answer->status === 'deleted') {
            throw QuestionRejected::because('the answer is already deleted');
        }

        $question = $this->nodeStore->find($answer->rootId);

        return $this->transactions->run(function () use ($answer, $question): ContentNode {
            $deleted = $this->nodes->transitionStatus($answer->id, 'deleted');

            if ($question !== null) {
                $this->store->decrementAnswerCount($question->id);
                $this->announce($deleted, $question, ['status', 'answers']);
            }

            return $deleted;
        });
    }

    /**
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    public function latestRevision(string $answerId): ?array
    {
        return $this->store->latestRevision($answerId);
    }

    private function requireOpenQuestion(string $questionId): ContentNode
    {
        $question = $this->nodeStore->find($questionId);

        if ($question === null || $question->type !== ContentNodeType::Question) {
            throw QuestionRejected::because('the question does not exist');
        }

        if ($question->status !== 'published') {
            // draft, moderated (closed) and deleted all refuse; the message says so once.
            throw QuestionRejected::because('the question is not open for answers');
        }

        return $question;
    }

    private function requireAnswer(string $answerId): ContentNode
    {
        $answer = $this->nodeStore->find($answerId);

        if ($answer === null || $answer->type !== ContentNodeType::Answer) {
            throw QuestionRejected::because('the answer does not exist');
        }

        return $answer;
    }

    /**
     * @param list<string> $changedFields
     */
    private function announce(ContentNode $answer, ContentNode $question, array $changedFields): void
    {
        $this->bus->publish(new ResourceChange(
            resourceType: 'answer',
            resourceId: $answer->id,
            locales: [$answer->locale],
            changedFields: $changedFields,
        ));

        // The thread root's page contains the answer, so it is invalidated too.
        $this->bus->publish(new ResourceChange(
            resourceType: 'question',
            resourceId: $question->rootId,
            locales: [$question->locale],
            changedFields: ['answers'],
        ));
    }

    /**
     * @param list<ContentBlock> $blocks
     */
    private function plainText(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            foreach ($block->data as $value) {
                if (is_string($value)) {
                    $parts[] = $value;
                }
            }
        }

        return trim(implode("\n\n", $parts));
    }
}
