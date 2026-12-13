<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Taxonomy;

use QuestionAnswer\Modules\Taxonomy\QuestionPage;
use QuestionAnswer\Modules\Taxonomy\TaxonomyStore;

/**
 * In-memory taxonomy, with the same keyset semantics as the SQL store.
 */
final class InMemoryTaxonomyStore implements TaxonomyStore
{
    /**
     * @var array<string, array{locale: string, slug: string, name: string}>
     */
    private array $topics = [];

    /**
     * @var array<string, array{locale: string, slug: string, title: string}>
     */
    private array $collections = [];

    /**
     * @var array<string, list<string>>
     */
    private array $topicQuestions = [];

    /**
     * @var array<string, array<string, int>>
     */
    private array $collectionQuestions = [];

    /**
     * Question ids that are published; anything else is filtered out of a listing.
     *
     * @var array<int|string, bool>
     */
    public array $published = [];

    public function slugExists(string $locale, string $slug, ?string $exceptId = null): bool
    {
        foreach ($this->topics as $id => $topic) {
            if ($id !== $exceptId && $topic['locale'] === $locale && $topic['slug'] === $slug) {
                return true;
            }
        }

        return false;
    }

    public function createTopic(string $id, string $locale, string $slug, string $name, ?string $description): void
    {
        $this->topics[$id] = ['locale' => $locale, 'slug' => $slug, 'name' => $name];
    }

    public function createCollection(string $id, string $locale, string $slug, string $title, ?string $description, bool $curated): void
    {
        $this->collections[$id] = ['locale' => $locale, 'slug' => $slug, 'title' => $title];
    }

    public function attachQuestion(string $topicId, string $questionId): void
    {
        if (!in_array($questionId, $this->topicQuestions[$topicId] ?? [], true)) {
            $this->topicQuestions[$topicId][] = $questionId;
        }
    }

    public function attachToCollection(string $collectionId, string $questionId, int $position): void
    {
        $this->collectionQuestions[$collectionId][$questionId] = $position;
    }

    public function questionsInTopic(string $topicId, ?string $afterId, int $limit): QuestionPage
    {
        $limit = max(1, min($limit, 100));

        $ids = array_values(array_filter(
            $this->topicQuestions[$topicId] ?? [],
            fn (string $id): bool => ($this->published[$id] ?? false)
                && ($afterId === null || $afterId === '' || $id > $afterId)
        ));

        sort($ids);

        $page = array_slice($ids, 0, $limit);
        $hasMore = count($ids) > $limit;

        return new QuestionPage($page, $hasMore ? $page[count($page) - 1] : null);
    }

    public function questionCountInTopic(string $topicId): int
    {
        return count(array_filter(
            $this->topicQuestions[$topicId] ?? [],
            fn (string $id): bool => $this->published[$id] ?? false
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function topic(string $id): ?array
    {
        return $this->topics[$id] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function collection(string $id): ?array
    {
        return $this->collections[$id] ?? null;
    }

    public function slugOf(string $topicId): ?string
    {
        return $this->topics[$topicId]['slug'] ?? null;
    }

    /**
     * @return array<string, int>
     */
    public function collectionPositions(string $collectionId): array
    {
        return $this->collectionQuestions[$collectionId] ?? [];
    }
}
