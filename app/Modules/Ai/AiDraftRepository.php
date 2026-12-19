<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

/**
 * Persistence contract for labelled AI drafts awaiting human editorial review (AI-003).
 */
interface AiDraftRepository
{
    public function save(AiDraft $draft): void;

    public function findById(string $draftId): ?AiDraft;
}
