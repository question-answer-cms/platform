<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Taxonomy;

/**
 * Persistence for topics, collections and their membership.
 *
 * The module owns its tables and reads question ids as opaque strings: it never imports the Questions
 * module, because the architecture forbids a sibling dependency and a topic genuinely does not need to
 * know how a question is modelled — only that it has an id and a visibility.
 */
interface TaxonomyStore
{
    public function slugExists(string $locale, string $slug, ?string $exceptId = null): bool;

    public function createTopic(string $id, string $locale, string $slug, string $name, ?string $description): void;

    public function createCollection(string $id, string $locale, string $slug, string $title, ?string $description, bool $curated): void;

    public function attachQuestion(string $topicId, string $questionId): void;

    public function attachToCollection(string $collectionId, string $questionId, int $position): void;

    /**
     * Published questions in a topic, ordered by id, with a keyset cursor.
     *
     * @return QuestionPage
     */
    public function questionsInTopic(string $topicId, ?string $afterId, int $limit): QuestionPage;

    public function questionCountInTopic(string $topicId): int;

    /**
     * @return array<string, mixed>|null
     */
    public function topic(string $id): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function collection(string $id): ?array;
}
