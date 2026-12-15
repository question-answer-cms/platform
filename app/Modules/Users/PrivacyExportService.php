<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Users;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Connection;

/**
 * A user's own data as a JSON archive (SEC-008).
 *
 * **Scope is the whole security property here**: the archive is built from queries filtered by the
 * requesting user's id, so another person's private rows are never selected in the first place — an
 * export that fetched everything and filtered in PHP would put the other user's data in memory and
 * one bug away from the archive. The archive also deliberately excludes `password_hash`, tokens,
 * MFA secrets and session ids: an export is personal data, not a credential dump.
 */
final class PrivacyExportService
{
    public const FORMAT_VERSION = 1;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PrivacyRejected When the actor asks for someone else's archive.
     */
    public function export(Actor $actor, string $userId): array
    {
        $this->authorise($actor, $userId);

        $account = $this->connection->fetchOne(
            'SELECT id, email, display_name, status, locale, mfa_required, created_at, updated_at FROM users WHERE id = ?',
            [$userId]
        );

        if ($account === null) {
            throw PrivacyRejected::because('the account does not exist');
        }

        $content = $this->connection->fetchAll(
            'SELECT id, type, parent_id, root_id, depth, status, visibility, locale, title, slug, body_text, score, created_at, updated_at '
            . 'FROM content_nodes WHERE author_id = ? ORDER BY id ASC',
            [$userId]
        );

        $revisions = $this->connection->fetchAll(
            'SELECT id, node_id, body_blocks, created_at FROM content_revisions WHERE editor_id = ? ORDER BY id ASC',
            [$userId]
        );

        $votes = $this->connection->fetchAll(
            'SELECT node_id, value, created_at, updated_at FROM votes WHERE user_id = ? ORDER BY node_id ASC',
            [$userId]
        );

        $bookmarks = $this->connection->fetchAll(
            'SELECT question_id, created_at FROM bookmarks WHERE user_id = ? ORDER BY question_id ASC',
            [$userId]
        );

        $notifications = $this->connection->fetchAll(
            'SELECT id, type, node_id, actor_id, created_at, read_at FROM notifications WHERE user_id = ? ORDER BY id ASC',
            [$userId]
        );

        $preferences = $this->connection->fetchAll(
            'SELECT type, enabled, updated_at FROM notification_preferences WHERE user_id = ? ORDER BY type ASC',
            [$userId]
        );

        return [
            'format_version' => self::FORMAT_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'account' => $this->map($account, [
                'id' => 'string',
                'email' => 'string',
                'display_name' => 'string',
                'status' => 'string',
                'locale' => 'string',
                'mfa_required' => 'int',
                'created_at' => 'string',
                'updated_at' => 'string',
            ]),
            'content' => array_map(fn (array $row): array => $this->map($row, [
                'id' => 'string',
                'type' => 'string',
                'parent_id' => 'nullable-string',
                'root_id' => 'string',
                'depth' => 'int',
                'status' => 'string',
                'visibility' => 'string',
                'locale' => 'string',
                'title' => 'nullable-string',
                'slug' => 'nullable-string',
                'body_text' => 'string',
                'score' => 'int',
                'created_at' => 'string',
                'updated_at' => 'string',
            ]), $content),
            'revisions' => array_map(fn (array $row): array => $this->map($row, [
                'id' => 'string',
                'node_id' => 'string',
                'body_blocks' => 'json',
                'created_at' => 'string',
            ]), $revisions),
            'votes' => array_map(fn (array $row): array => $this->map($row, [
                'node_id' => 'string',
                'value' => 'int',
                'created_at' => 'string',
                'updated_at' => 'string',
            ]), $votes),
            'bookmarks' => array_map(fn (array $row): array => $this->map($row, [
                'question_id' => 'string',
                'created_at' => 'string',
            ]), $bookmarks),
            'notifications' => array_map(fn (array $row): array => $this->map($row, [
                'id' => 'string',
                'type' => 'string',
                'node_id' => 'string',
                'actor_id' => 'nullable-string',
                'created_at' => 'string',
                'read_at' => 'nullable-string',
            ]), $notifications),
            'notification_preferences' => array_map(fn (array $row): array => $this->map($row, [
                'type' => 'string',
                'enabled' => 'int',
                'updated_at' => 'string',
            ]), $preferences),
        ];
    }

    /**
     * @throws PrivacyRejected
     */
    public function exportJson(Actor $actor, string $userId): string
    {
        return json_encode($this->export($actor, $userId), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }

    /**
     * @throws PrivacyRejected
     */
    private function authorise(Actor $actor, string $userId): void
    {
        if ($actor->userId === null || $actor->userId === '') {
            throw PrivacyRejected::because('an anonymous actor cannot export data');
        }

        if ($actor->userId !== $userId) {
            throw PrivacyRejected::because('you can only export your own data');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $shape
     *
     * @return array<string, mixed>
     */
    private function map(array $row, array $shape): array
    {
        $out = [];

        foreach ($shape as $key => $type) {
            $value = $row[$key] ?? null;

            $out[$key] = match ($type) {
                'int' => (int) $value,
                'nullable-string' => $value === null ? null : (string) $value,
                'json' => json_decode((string) $value, true),
                default => (string) $value,
            };
        }

        return $out;
    }
}
