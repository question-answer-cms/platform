<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Modules\Questions\Citation;
use QuestionAnswer\Modules\Questions\CitationStore;

/**
 * In-memory citations and canonical answers.
 */
final class InMemoryCitationStore implements CitationStore
{
    /**
     * @var array<string, list<Citation>>
     */
    private array $citations = [];

    /**
     * @var array<string, string>
     */
    private array $canonical = [];

    /**
     * @var array<string, string>
     */
    private array $answerParents = [];

    public function add(string $nodeId, Citation $citation): string
    {
        foreach ($this->citations[$nodeId] ?? [] as $existing) {
            if ($existing->url === $citation->url) {
                throw new \PDOException('duplicate citation');
            }
        }

        $this->citations[$nodeId][] = $citation;

        return $citation->id;
    }

    public function forNode(string $nodeId): array
    {
        return $this->citations[$nodeId] ?? [];
    }

    public function markVerified(string $citationId): bool
    {
        foreach ($this->citations as $nodeId => $citations) {
            $updated = [];
            $found = false;

            foreach ($citations as $citation) {
                if ($citation->id === $citationId) {
                    $updated[] = new Citation(
                        $citation->id,
                        $citation->url,
                        $citation->title,
                        $citation->accessedAt,
                        true,
                    );
                    $found = true;

                    continue;
                }

                $updated[] = $citation;
            }

            if ($found) {
                $this->citations[$nodeId] = $updated;

                return true;
            }
        }

        return false;
    }
    public function setCanonicalAnswer(string $questionId, ?string $answerId): void
    {
        if ($answerId === null) {
            unset($this->canonical[$questionId]);

            return;
        }

        $this->canonical[$questionId] = $answerId;
    }

    public function canonicalAnswer(string $questionId): ?string
    {
        return $this->canonical[$questionId] ?? null;
    }

    public function answerBelongsTo(string $answerId, string $questionId): bool
    {
        return ($this->answerParents[$answerId] ?? null) === $questionId;
    }

    public function answer(string $answerId, string $questionId): void
    {
        $this->answerParents[$answerId] = $questionId;
    }
}
