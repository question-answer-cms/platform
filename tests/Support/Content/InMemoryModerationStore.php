<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Content;

use QuestionAnswer\Modules\Questions\ModerationStore;

/**
 * In-memory moderation metadata.
 */
final class InMemoryModerationStore implements ModerationStore
{
    /**
     * @var array<string, array{reason: string|null, lockedAt: string|null, verification: string}>
     */
    private array $metadata = [];

    public function metadata(string $nodeId): ?array
    {
        return $this->metadata[$nodeId] ?? null;
    }

    public function saveReason(string $nodeId, ?string $reason): void
    {
        $this->initialize($nodeId);
        $this->metadata[$nodeId]['reason'] = $reason;
    }

    public function setLocked(string $nodeId, bool $locked): void
    {
        $this->initialize($nodeId);
        $this->metadata[$nodeId]['lockedAt'] = $locked ? gmdate('Y-m-d H:i:s') : null;
    }

    public function setVerification(string $nodeId, string $state): void
    {
        $this->initialize($nodeId);
        $this->metadata[$nodeId]['verification'] = $state;
    }

    private function initialize(string $nodeId): void
    {
        $this->metadata[$nodeId] ??= ['reason' => null, 'lockedAt' => null, 'verification' => 'unverified'];
    }
}
