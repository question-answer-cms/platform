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
 * Creating, editing, closing and deleting questions.
 *
 * Four rules that are easy to get wrong:
 *
 * 1. **Authorisation comes first**, before validation: an unauthorised caller must not learn from an
 *    error message whether a slug is taken or a title too short.
 * 2. **Every edit writes a revision**, so a moderation dispute is answerable from the record rather
 *    than from memory.
 * 3. **A slug is fixed once published.** Changing it would break every shared link and every search
 *    result; a draft may still be renamed freely.
 * 4. **Uniqueness is enforced by the database as well as this service.** The pre-check gives a good
 *    error; the unique key closes the race.
 */
final class QuestionService
{
    public function __construct(
        private readonly ContentNodeService $nodes,
        private readonly ContentNodeStore $nodeStore,
        private readonly QuestionStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @throws QuestionRejected
     */
    public function create(Actor $actor, QuestionInput $input): ContentNode
    {
        // Before validation: see the class note.
        $this->authorizer->authorize($actor, 'question.create', 'question');

        $slug = $this->chooseSlug($input, null);

        return $this->transactions->run(function () use ($actor, $input, $slug): ContentNode {
            $node = $this->nodes->create(
                type: ContentNodeType::Question,
                parentId: null,
                authorId: $actor->userId ?? '',
                locale: $input->locale,
                status: 'draft',
                visibility: 'public',
                bodyText: $this->plainText($input->blocks),
            );

            $this->store->saveTitleAndSlug($node->id, trim($input->title), $slug);
            $this->store->addRevision($node->id, $input->blocks, $actor->userId ?? '');

            $this->announce($node, ['title', 'slug', 'body', 'created'], false);

            return $node;
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function edit(Actor $actor, string $questionId, QuestionInput $input): void
    {
        $this->authorizer->authorize($actor, 'question.edit', 'question');

        $node = $this->requireNode($questionId);
        $stored = $this->store->titleAndSlug($questionId);

        if ($stored === null) {
            throw QuestionRejected::because('the question does not exist');
        }

        $slug = $input->slug ?? $stored['slug'] ?? Slug::fromTitle($input->title);

        Slug::assertValid($slug);

        $slugChanged = $slug !== $stored['slug'];

        if ($slugChanged && $node->status !== 'draft') {
            throw QuestionRejected::because('a slug cannot change after the question is published');
        }

        if ($slugChanged && $this->store->slugExists($input->locale, $slug, $questionId)) {
            throw QuestionRejected::because('that slug is already used in this locale');
        }

        $this->transactions->run(function () use ($actor, $input, $node, $slug): void {
            $this->store->saveTitleAndSlug($node->id, trim($input->title), $slug);
            $this->store->addRevision($node->id, $input->blocks, $actor->userId ?? '');

            $this->announce($node, ['title', 'slug', 'body'], false);
        });
    }

    /**
     * Publish a draft. Separate from creation because a slug is only fixed once published, and an
     * author may keep a draft private while writing it.
     *
     * @throws QuestionRejected
     */
    public function publish(Actor $actor, string $questionId): ContentNode
    {
        $this->authorizer->authorize($actor, 'question.publish', 'question');

        return $this->nodes->transitionStatus($questionId, 'published');
    }

    /**
     * Close a question to new answers and edits.
     *
     * @throws QuestionRejected
     */
    public function close(Actor $actor, string $questionId): ContentNode
    {
        $this->authorizer->authorize($actor, 'question.close', 'question');

        return $this->nodes->transitionStatus($questionId, 'moderated');
    }

    /**
     * @throws QuestionRejected
     */
    public function delete(Actor $actor, string $questionId): ContentNode
    {
        $this->authorizer->authorize($actor, 'question.delete', 'question');

        return $this->nodes->transitionStatus($questionId, 'deleted');
    }

    /**
     * @return array{id: string, blocks: list<array{type: string, data: array<string, mixed>}>}|null
     */
    public function latestRevision(string $questionId): ?array
    {
        return $this->store->latestRevision($questionId);
    }

    private function chooseSlug(QuestionInput $input, ?string $exceptNodeId): string
    {
        $base = $input->slug ?? Slug::fromTitle($input->title);

        Slug::assertValid($base);

        if (!$this->store->slugExists($input->locale, $base, $exceptNodeId)) {
            return $base;
        }

        // Deterministic suffixes rather than a random one: a link stays guessable and a second
        // question with the same title reads as "-2", not as a hash.
        for ($suffix = 2; $suffix <= 20; $suffix++) {
            $candidate = substr($base, 0, Slug::MAX_LENGTH - strlen((string) $suffix) - 1) . '-' . $suffix;

            if (!$this->store->slugExists($input->locale, $candidate, $exceptNodeId)) {
                return $candidate;
            }
        }

        throw QuestionRejected::because('that title has been used too many times in this locale');
    }

    private function requireNode(string $questionId): ContentNode
    {
        $node = $this->nodeStore->find($questionId);

        if ($node === null || $node->type !== ContentNodeType::Question) {
            throw QuestionRejected::because('the question does not exist');
        }

        return $node;
    }

    /**
     * @param list<string> $changedFields
     */
    private function announce(ContentNode $node, array $changedFields, bool $becameNonPublic): void
    {
        $this->bus->publish(new ResourceChange(
            resourceType: 'question',
            resourceId: $node->id,
            locales: [$node->locale],
            changedFields: $changedFields,
            becameNonPublic: $becameNonPublic,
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
