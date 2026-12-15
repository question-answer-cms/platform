<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Comments on questions and answers.
 *
 * A comment is **a separate type from a clarification** — the two have different meanings (a comment
 * responds; a clarification asks) and different presentation, and a comment never counts as an answer.
 * The service only creates the node and its revision; the answer counter is never touched here, which
 * is what "never count as answers" means in code: there is no call that could count one.
 *
 * A comment attaches to a question or an answer. The structural rules (QA-001) allow more parents for a
 * comment, so the narrower product rule is stated here, like a clarification's.
 */
final class CommentService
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
    public function create(Actor $actor, string $parentId, AnswerInput $input): ContentNode
    {
        $this->authorizer->authorize($actor, 'comment.create', 'content');

        $parent = $this->requirePublished($parentId);

        if ($parent->type !== ContentNodeType::Question && $parent->type !== ContentNodeType::Answer) {
            throw QuestionRejected::because('a comment attaches to a question or an answer');
        }

        $actorId = $actor->userId ?? '';

        if ($actorId === '') {
            throw QuestionRejected::because('an anonymous actor cannot comment');
        }

        return $this->transactions->run(function () use ($actorId, $parent, $input): ContentNode {
            $node = $this->nodes->create(
                type: ContentNodeType::Comment,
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
