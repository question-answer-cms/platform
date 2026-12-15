<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Clarifications on a question or answer, and replies to a clarification.
 *
 * The structural rules live in `ContentNodeRules`, but this service states the product rule as well:
 * a clarification attaches to a question or an answer, and a reply attaches to a clarification. A
 * clarification beneath a clarification is structurally allowed by the rules (QA-001) yet not what
 * this task means by "replies to a clarification"; the reply type is what a reader expects there.
 *
 * The parent must be published: a clarification on a draft or a moderated node would hang beneath
 * something nobody can see, and a deleted parent has no thread left to attach to.
 */
final class ClarificationService
{
    public function __construct(
        private readonly ContentNodeService $nodes,
        private readonly ContentNodeStore $nodeStore,
        private readonly QuestionStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
    ) {
    }

    /**
     * @throws QuestionRejected
     */
    public function clarify(Actor $actor, string $parentId, AnswerInput $input): ContentNode
    {
        $this->authorizer->authorize($actor, 'clarification.create', 'content');

        $parent = $this->requirePublished($parentId);

        if ($parent->type !== ContentNodeType::Question && $parent->type !== ContentNodeType::Answer) {
            throw QuestionRejected::because('a clarification attaches to a question or an answer');
        }

        return $this->create($actor, $parent, ContentNodeType::Clarification, $input);
    }

    /**
     * @throws QuestionRejected
     */
    public function reply(Actor $actor, string $clarificationId, AnswerInput $input): ContentNode
    {
        $this->authorizer->authorize($actor, 'reply.create', 'content');

        $parent = $this->requirePublished($clarificationId);

        if ($parent->type !== ContentNodeType::Clarification) {
            throw QuestionRejected::because('a reply attaches to a clarification');
        }

        return $this->create($actor, $parent, ContentNodeType::Reply, $input);
    }

    private function create(Actor $actor, ContentNode $parent, ContentNodeType $type, AnswerInput $input): ContentNode
    {
        $actorId = $actor->userId ?? '';

        if ($actorId === '') {
            throw QuestionRejected::because('an anonymous actor cannot post');
        }

        return $this->transactions->run(function () use ($actorId, $parent, $type, $input): ContentNode {
            $node = $this->nodes->create(
                type: $type,
                parentId: $parent->id,
                authorId: $actorId,
                locale: $parent->locale,
                status: 'published',
                visibility: 'public',
                bodyText: $this->plainText($input->blocks),
            );

            $this->store->addRevision($node->id, $input->blocks, $actorId);

            return $node;
        });
    }

    private function requirePublished(string $id): ContentNode
    {
        $node = $this->nodeStore->find($id);

        if ($node === null) {
            throw QuestionRejected::because('the parent does not exist');
        }

        if ($node->status !== 'published') {
            throw QuestionRejected::because('the parent is not published');
        }

        return $node;
    }

    /**
     * @param list<\QuestionAnswer\Contracts\Content\ContentBlock> $blocks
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
