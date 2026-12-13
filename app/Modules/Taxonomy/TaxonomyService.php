<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Taxonomy;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Cache\InvalidationBus;
use QuestionAnswer\Contracts\Cache\ResourceChange;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Topics, collections and attaching questions to them.
 *
 * Authorisation is per operation: creating taxonomy is an editorial act, and attaching a question to a
 * topic is a smaller one that a curator may hold without the ability to invent topics. The service
 * takes question ids as opaque strings — the module does not know how a question is modelled, only that
 * it has an id.
 */
final class TaxonomyService
{
    public function __construct(
        private readonly TaxonomyStore $store,
        private readonly Authorizer $authorizer,
        private readonly TransactionManager $transactions,
        private readonly InvalidationBus $bus,
    ) {
    }

    /**
     * @throws TaxonomyRejected
     */
    public function createTopic(Actor $actor, TaxonomyInput $input): string
    {
        $this->authorizer->authorize($actor, 'topic.create', 'topic');

        $slug = $this->chooseSlug($input);

        $id = $this->newId();

        $this->transactions->run(function () use ($id, $input, $slug): void {
            $this->store->createTopic($id, $input->locale, $slug, trim($input->name), $input->description);
        });

        $this->bus->publish(new ResourceChange('topic', $id, [$input->locale], ['created']));

        return $id;
    }

    /**
     * @throws TaxonomyRejected
     */
    public function createCollection(Actor $actor, TaxonomyInput $input, bool $curated = true): string
    {
        $this->authorizer->authorize($actor, 'collection.create', 'collection');

        $slug = $input->slug ?? TaxonomyInput::slugFrom($input->name);
        TaxonomyInput::assertSlug($slug);

        if ($this->store->slugExists($input->locale, $slug)) {
            throw TaxonomyRejected::because('that collection slug is already used in this locale');
        }

        $id = $this->newId();

        $this->transactions->run(function () use ($id, $input, $slug, $curated): void {
            $this->store->createCollection($id, $input->locale, $slug, trim($input->name), $input->description, $curated);
        });

        $this->bus->publish(new ResourceChange('collection', $id, [$input->locale], ['created']));

        return $id;
    }

    /**
     * @throws TaxonomyRejected
     */
    public function attachQuestion(Actor $actor, string $topicId, string $questionId): void
    {
        $this->authorizer->authorize($actor, 'topic.attach', 'topic');

        if ($this->store->topic($topicId) === null) {
            throw TaxonomyRejected::because('the topic does not exist');
        }

        $this->transactions->run(function () use ($topicId, $questionId): void {
            $this->store->attachQuestion($topicId, $questionId);
        });

        // The topic page lists the question, so it must not stay warm.
        $this->bus->publish(new ResourceChange('topic', $topicId, [], ['questions']));
    }

    /**
     * @throws TaxonomyRejected
     */
    public function addToCollection(Actor $actor, string $collectionId, string $questionId, int $position = 0): void
    {
        $this->authorizer->authorize($actor, 'collection.edit', 'collection');

        if ($this->store->collection($collectionId) === null) {
            throw TaxonomyRejected::because('the collection does not exist');
        }

        if ($position < 0 || $position > 100_000) {
            throw TaxonomyRejected::because('the position is out of range');
        }

        $this->transactions->run(function () use ($collectionId, $questionId, $position): void {
            $this->store->attachToCollection($collectionId, $questionId, $position);
        });

        $this->bus->publish(new ResourceChange('collection', $collectionId, [], ['questions']));
    }

    /**
     * @throws TaxonomyRejected
     */
    public function questionsInTopic(string $topicId, ?string $afterId = null, int $limit = 20): QuestionPage
    {
        if ($this->store->topic($topicId) === null) {
            throw TaxonomyRejected::because('the topic does not exist');
        }

        return $this->store->questionsInTopic($topicId, $afterId, $limit);
    }

    /**
     * @throws TaxonomyRejected
     */
    public function questionCount(string $topicId): int
    {
        return $this->store->questionCountInTopic($topicId);
    }

    private function chooseSlug(TaxonomyInput $input): string
    {
        $base = $input->slug ?? TaxonomyInput::slugFrom($input->name);
        TaxonomyInput::assertSlug($base);

        if (!$this->store->slugExists($input->locale, $base)) {
            return $base;
        }

        for ($suffix = 2; $suffix <= 20; $suffix++) {
            $candidate = substr($base, 0, TaxonomyInput::MAX_SLUG - strlen((string) $suffix) - 1) . '-' . $suffix;

            if (!$this->store->slugExists($input->locale, $candidate)) {
                return $candidate;
            }
        }

        throw TaxonomyRejected::because('that name has been used too many times in this locale');
    }

    private function newId(): string
    {
        return (string) random_int(1, 2 ** 62);
    }
}
