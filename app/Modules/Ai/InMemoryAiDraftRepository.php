<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * In-memory `AiDraftRepository` implementation for tests and lightweight workflows (AI-003).
 */
final class InMemoryAiDraftRepository implements AiDraftRepository
{
    /**
     * @var array<string, AiDraft>
     */
    private array $drafts = [];

    public function save(AiDraft $draft): void
    {
        $this->drafts[$draft->draftId] = $draft;
    }

    public function findById(string $draftId): ?AiDraft
    {
        return $this->drafts[$draftId] ?? null;
    }
}
