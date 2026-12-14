<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Attaching citations and marking the canonical answer.
 *
 * Two editorial powers, deliberately separate from the asker's:
 *
 * - **A citation** is a source claim; attaching one is authorised, and marking one verified is a
 *   separate ability, because "I added a link" and "I checked the link" are not the same statement.
 * - **The canonical answer** is what the site considers the best reference answer, which is an editorial
 *   judgement and therefore not the asker's accepted answer. The two coexist on purpose.
 */
final class CitationService
{
    public function __construct(
        private readonly CitationStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @throws QuestionRejected
     */
    public function attach(Actor $actor, string $nodeId, CitationInput $input): Citation
    {
        $this->authorizer->authorize($actor, 'citation.attach', 'content');

        $citation = new Citation(
            id: (string) random_int(1, 2 ** 62),
            url: $input->url,
            title: trim($input->title),
            accessedAt: $input->accessedAt,
            verified: false,
        );

        try {
            $this->transactions->run(function () use ($nodeId, $citation): void {
                $this->store->add($nodeId, $citation);
            });
        } catch (\PDOException) {
            // The unique key is (node_id, url_hash): the same source cannot be cited twice on a node.
            throw QuestionRejected::because('that source is already cited on this content');
        }

        $this->bus->publish(new ResourceChange('content', $nodeId, [], ['citations']));

        return $citation;
    }

    /**
     * @return list<Citation>
     */
    public function forNode(string $nodeId): array
    {
        return $this->store->forNode($nodeId);
    }

    /**
     * @throws QuestionRejected
     */
    public function verify(Actor $actor, string $citationId): void
    {
        $this->authorizer->authorize($actor, 'citation.verify', 'content');

        $this->transactions->run(function () use ($citationId): void {
            if (!$this->store->markVerified($citationId)) {
                throw QuestionRejected::because('the citation does not exist');
            }
        });
    }

    /**
     * @throws QuestionRejected
     */
    public function markCanonical(Actor $actor, string $questionId, string $answerId): void
    {
        $this->authorizer->authorize($actor, 'answer.canonical', 'content');

        if (!$this->store->answerBelongsTo($answerId, $questionId)) {
            throw QuestionRejected::because('that answer does not belong to this question');
        }

        $this->transactions->run(function () use ($questionId, $answerId): void {
            $this->store->setCanonicalAnswer($questionId, $answerId);
        });

        $this->bus->publish(new ResourceChange('question', $questionId, [], ['canonical_answer']));
    }

    /**
     * @throws QuestionRejected
     */
    public function clearCanonical(Actor $actor, string $questionId): void
    {
        $this->authorizer->authorize($actor, 'answer.canonical', 'content');

        if ($this->store->canonicalAnswer($questionId) === null) {
            throw QuestionRejected::because('the question has no canonical answer');
        }

        $this->transactions->run(function () use ($questionId): void {
            $this->store->setCanonicalAnswer($questionId, null);
        });

        $this->bus->publish(new ResourceChange('question', $questionId, [], ['canonical_answer']));
    }

    public function canonicalAnswer(string $questionId): ?string
    {
        return $this->store->canonicalAnswer($questionId);
    }
}
