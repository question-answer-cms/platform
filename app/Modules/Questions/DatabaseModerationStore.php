<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * The SQL adapter for moderation metadata and verification.
 */
final class DatabaseModerationStore implements ModerationStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function metadata(string $nodeId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT moderation_reason, locked_at, verification_state FROM content_nodes WHERE id = ?',
            [$nodeId]
        );

        if ($row === null) {
            return null;
        }

        return [
            'reason' => $row['moderation_reason'] === null ? null : (string) $row['moderation_reason'],
            'lockedAt' => $row['locked_at'] === null ? null : (string) $row['locked_at'],
            'verification' => (string) ($row['verification_state'] ?? 'unverified'),
        ];
    }

    public function saveReason(string $nodeId, ?string $reason): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET moderation_reason = ?, updated_at = ? WHERE id = ?',
            [$reason, $this->now(), $nodeId]
        );
    }

    public function setLocked(string $nodeId, bool $locked): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET locked_at = ?, updated_at = ? WHERE id = ?',
            [$locked ? $this->now() : null, $this->now(), $nodeId]
        );
    }

    public function setVerification(string $nodeId, string $state): void
    {
        $this->connection->execute(
            'UPDATE content_nodes SET verification_state = ?, updated_at = ? WHERE id = ?',
            [$state, $this->now(), $nodeId]
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
