<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Account deletion: anonymise authored content, keep threads intact, purge personal data.
 *
 * The order is the point:
 *
 * 1. **Authored content is anonymised, never deleted.** The rows stay under a single "Deleted user"
 *    identity, so a question's answers, clarifications and replies keep pointing at a real node and
 *    the thread does not break. The foreign keys forbid deleting the user while nodes reference it,
 *    which is exactly the safety net wanted here.
 * 2. **Everything that exists only to serve the person is purged** per `PrivacyRetention`: sessions,
 *    tokens, MFA credentials, bookmarks, notifications, preferences, votes and role assignments.
 * 3. **The account row goes last**, so cascades and SET NULLs finish the job while the id is still
 *    known.
 */
final class PrivacyDeletionService
{
    /** The fixed identity authored content is reassigned to. */
    public const ANONYMISED_AUTHOR_ID = '0';

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
        private readonly PrivacyRetention $retention = new PrivacyRetention(),
    ) {
    }

    /**
     * Record that the person asked for deletion. The actual erasure is `erase()`; recording the
     * request first gives an audit trail even if the erasure has to be retried.
     *
     * @throws PrivacyRejected
     */
    public function requestDeletion(Actor $actor, string $userId): string
    {
        $this->authorise($actor, $userId);

        $requestId = (string) random_int(1, 2 ** 62);

        $this->connection->execute(
            'INSERT INTO audit_events (id, occurred_at, actor_id, action, target_type, target_id, details) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $requestId,
                $this->now(),
                $userId,
                'privacy.deletion_requested',
                'user',
                $userId,
                json_encode(['requested' => true], JSON_THROW_ON_ERROR),
            ]
        );

        return $requestId;
    }

    /**
     * @throws PrivacyRejected
     */
    public function erase(Actor $actor, string $userId): void
    {
        $this->authorise($actor, $userId);

        $this->transactions->run(function () use ($userId): void {
            $exists = $this->connection->fetchOne('SELECT id FROM users WHERE id = ?', [$userId]);

            if ($exists === null) {
                throw PrivacyRejected::because('the account does not exist');
            }

            $this->ensureAnonymisedAuthor();

            $this->connection->execute(
                'UPDATE content_nodes SET author_id = ? WHERE author_id = ?',
                [self::ANONYMISED_AUTHOR_ID, $userId]
            );

            $this->connection->execute(
                'UPDATE content_revisions SET editor_id = ? WHERE editor_id = ?',
                [self::ANONYMISED_AUTHOR_ID, $userId]
            );

            foreach (PrivacyRetention::PURGE_TABLES as $table) {
                $this->connection->execute('DELETE FROM ' . $table . ' WHERE user_id = ?', [$userId]);
            }

            // The audit record is written before the account row goes; its actor FK is SET NULL on delete.
            $this->connection->execute(
                'INSERT INTO audit_events (id, occurred_at, actor_id, action, target_type, target_id, details) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    (string) random_int(1, 2 ** 62),
                    $this->now(),
                    $userId,
                    'privacy.account_deleted',
                    'user',
                    $userId,
                    json_encode([
                        'anonymised_content' => true,
                        'purged' => PrivacyRetention::PURGE_TABLES,
                    ], JSON_THROW_ON_ERROR),
                ]
            );

            $this->connection->execute('DELETE FROM users WHERE id = ?', [$userId]);
        });
    }

    /**
     * @return array<string, array{treatment: string, days: int}>
     */
    public function retentionTable(): array
    {
        return $this->retention->table();
    }

    /**
     * @throws PrivacyRejected
     */
    private function authorise(Actor $actor, string $userId): void
    {
        if ($actor->userId === null || $actor->userId === '') {
            throw PrivacyRejected::because('an anonymous actor cannot delete an account');
        }

        if ($actor->userId !== $userId) {
            throw PrivacyRejected::because('you can only delete your own account');
        }
    }

    /**
     * The single "Deleted user" identity: disabled, no credentials, never able to sign in.
     */
    private function ensureAnonymisedAuthor(): void
    {
        $this->connection->execute(
            'INSERT INTO users (id, email, display_name, password_hash, status, locale, mfa_required, created_at, updated_at) '
            . "VALUES (?, 'deleted-user@invalid', 'Deleted user', NULL, 'disabled', 'en', 0, ?, ?) "
            . 'ON DUPLICATE KEY UPDATE id = id',
            [self::ANONYMISED_AUTHOR_ID, $this->now(), $this->now()]
        );
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
