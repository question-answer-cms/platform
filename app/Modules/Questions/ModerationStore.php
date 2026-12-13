<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

/**
 * Moderation metadata and the editorial verification state.
 *
 * Kept apart from `ContentNodeStore` because it is a different concern: the node store owns thread
 * structure, this owns the editorial judgement recorded about a node.
 */
interface ModerationStore
{
    /**
     * @return array{reason: string|null, lockedAt: string|null, verification: string}|null
     */
    public function metadata(string $nodeId): ?array;

    public function saveReason(string $nodeId, ?string $reason): void;

    public function setLocked(string $nodeId, bool $locked): void;

    public function setVerification(string $nodeId, string $state): void;
}
