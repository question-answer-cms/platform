<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Questions;

use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\TransactionManager;

/**
 * Translation groups and stale detection (I18N-004).
 *
 * One group links per-locale records; **each record keeps its own revision chain**, so the original
 * and the translation are edited independently and neither overwrites the other.
 *
 * Staleness is a **revision hash**, not a timestamp. A link records the hash of the source revision it
 * was translated from; when the source's latest revision hash differs, the dependent is stale. A
 * timestamp would be wrong in both directions: a touched-but-unchanged source would mark everything
 * stale, and two edits within the same second would mark nothing. Comparing hashes is exact.
 */
final class TranslationService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionManager $transactions,
    ) {
    }

    /**
     * Start a group with the given node as its source. Returns the group id as hex.
     *
     * @throws QuestionRejected
     */
    public function createGroup(string $sourceNodeId): string
    {
        return $this->transactions->run(function () use ($sourceNodeId): string {
            $node = $this->node($sourceNodeId);

            $existing = $this->connection->fetchOne('SELECT node_id FROM translation_links WHERE node_id = ?', [$sourceNodeId]);

            if ($existing !== null) {
                throw QuestionRejected::because('the node already belongs to a translation group');
            }

            $group = random_bytes(16);
            $revision = $this->latestRevision($sourceNodeId);

            $this->connection->execute(
                'INSERT INTO translation_groups (id, created_at, updated_at) VALUES (?, ?, ?)',
                [$group, $this->now(), $this->now()]
            );

            $this->insertLink($sourceNodeId, $group, (string) $node['locale'], $sourceNodeId, $revision);

            $this->connection->execute(
                'UPDATE content_nodes SET translation_group_id = ? WHERE id = ?',
                [$group, $sourceNodeId]
            );

            return bin2hex($group);
        });
    }

    /**
     * Add a node as a translation in an existing group.
     *
     * @throws QuestionRejected
     */
    public function addTranslation(string $groupIdHex, string $nodeId): void
    {
        $group = @hex2bin($groupIdHex);

        if ($group === false || strlen($group) !== 16) {
            throw QuestionRejected::because('the translation group id is not valid');
        }

        $this->transactions->run(function () use ($group, $nodeId): void {
            $node = $this->node($nodeId);

            $groupRow = $this->connection->fetchOne('SELECT id FROM translation_groups WHERE id = ?', [$group]);

            if ($groupRow === null) {
                throw QuestionRejected::because('the translation group does not exist');
            }

            $link = $this->connection->fetchOne('SELECT node_id FROM translation_links WHERE node_id = ?', [$nodeId]);

            if ($link !== null) {
                throw QuestionRejected::because('the node already belongs to a translation group');
            }

            $sameLocale = $this->connection->fetchOne(
                'SELECT node_id FROM translation_links WHERE group_id = ? AND locale = ?',
                [$group, (string) $node['locale']]
            );

            if ($sameLocale !== null) {
                throw QuestionRejected::because('the group already has a record for this locale');
            }

            $sourceLink = $this->connection->fetchOne(
                'SELECT node_id FROM translation_links WHERE group_id = ? AND node_id = source_node_id LIMIT 1',
                [$group]
            );

            if ($sourceLink === null) {
                throw QuestionRejected::because('the group has no source');
            }

            $sourceNodeId = (string) $sourceLink['node_id'];
            $sourceRevision = $this->latestRevision($sourceNodeId);

            $this->insertLink($nodeId, $group, (string) $node['locale'], $sourceNodeId, $sourceRevision);

            $this->connection->execute(
                'UPDATE content_nodes SET translation_group_id = ? WHERE id = ?',
                [$group, $nodeId]
            );
        });
    }

    /**
     * Re-evaluate staleness after the source's revisions changed. Returns the stale dependent count.
     *
     * @throws QuestionRejected
     */
    public function editSource(string $sourceNodeId): int
    {
        return $this->transactions->run(function () use ($sourceNodeId): int {
            $link = $this->connection->fetchOne(
                'SELECT group_id FROM translation_links WHERE node_id = ? AND node_id = source_node_id',
                [$sourceNodeId]
            );

            if ($link === null) {
                throw QuestionRejected::because('the node is not the source of a translation group');
            }

            $group = (string) $link['group_id'];
            $revision = $this->latestRevision($sourceNodeId);

            $this->connection->execute(
                'UPDATE translation_links SET source_revision_id = ?, source_hash = ?, stale = 0, updated_at = ? WHERE node_id = ?',
                [$revision['id'] ?? null, $revision['hash'] ?? null, $this->now(), $sourceNodeId]
            );

            $dependents = $this->connection->fetchAll(
                'SELECT node_id, source_hash FROM translation_links WHERE group_id = ? AND node_id <> ?',
                [$group, $sourceNodeId]
            );

            $stale = 0;

            foreach ($dependents as $dependent) {
                $isStale = !$this->sameHash($dependent['source_hash'], $revision['hash'] ?? null);
                $stale += $isStale ? 1 : 0;

                $this->connection->execute(
                    'UPDATE translation_links SET stale = ?, updated_at = ? WHERE node_id = ?',
                    [$isStale ? 1 : 0, $this->now(), (string) $dependent['node_id']]
                );
            }

            return $stale;
        });
    }

    /**
     * A translator has updated the translation against the current source revision.
     *
     * @throws QuestionRejected
     */
    public function markTranslated(string $nodeId): void
    {
        $this->transactions->run(function () use ($nodeId): void {
            $link = $this->connection->fetchOne(
                'SELECT source_node_id FROM translation_links WHERE node_id = ? AND node_id <> source_node_id',
                [$nodeId]
            );

            if ($link === null) {
                throw QuestionRejected::because('the node is not a translation');
            }

            $sourceRevision = $this->latestRevision((string) $link['source_node_id']);

            $this->connection->execute(
                'UPDATE translation_links SET source_revision_id = ?, source_hash = ?, stale = 0, updated_at = ? WHERE node_id = ?',
                [$sourceRevision['id'] ?? null, $sourceRevision['hash'] ?? null, $this->now(), $nodeId]
            );
        });
    }

    /**
     * @return array{
     *     group: string|null,
     *     locale: string,
     *     stale: bool,
     *     recordedSourceHash: string|null,
     *     currentSourceHash: string|null,
     *     sourceNodeId: string|null
     * }
     */
    public function status(string $nodeId): array
    {
        $node = $this->connection->fetchOne('SELECT locale FROM content_nodes WHERE id = ?', [$nodeId]);
        $link = $this->connection->fetchOne(
            'SELECT group_id, locale, source_node_id, source_hash, stale FROM translation_links WHERE node_id = ?',
            [$nodeId]
        );

        if ($node === null || $link === null) {
            return [
                'group' => null,
                'locale' => $node === null ? '' : (string) $node['locale'],
                'stale' => false,
                'recordedSourceHash' => null,
                'currentSourceHash' => null,
                'sourceNodeId' => null,
            ];
        }

        $sourceRevision = $this->latestRevision((string) $link['source_node_id']);

        return [
            'group' => bin2hex((string) $link['group_id']),
            'locale' => (string) $link['locale'],
            'stale' => (int) $link['stale'] === 1,
            'recordedSourceHash' => $link['source_hash'] === null ? null : bin2hex((string) $link['source_hash']),
            'currentSourceHash' => $sourceRevision === null ? null : bin2hex($sourceRevision['hash'] ?? ''),
            'sourceNodeId' => (string) $link['source_node_id'],
        ];
    }

    /**
     * @param array{id: string, hash: string|null}|null $sourceRevision
     *
     * @throws QuestionRejected
     */
    private function insertLink(string $nodeId, string $group, string $locale, string $sourceNodeId, ?array $sourceRevision): void
    {
        $this->connection->execute(
            'INSERT INTO translation_links (node_id, group_id, locale, source_node_id, source_revision_id, source_hash, stale, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, 0, ?)',
            [
                $nodeId,
                $group,
                $locale,
                $sourceNodeId,
                $sourceRevision['id'] ?? null,
                $sourceRevision['hash'] ?? null,
                $this->now(),
            ]
        );
    }

    /**
     * @return array{id: string, hash: string|null}|null
     */
    private function latestRevision(string $nodeId): ?array
    {
        $row = $this->connection->fetchOne(
            'SELECT id, body_blocks FROM content_revisions WHERE node_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$nodeId]
        );

        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'hash' => hash('sha256', (string) $row['body_blocks'], true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function node(string $nodeId): array
    {
        $node = $this->connection->fetchOne('SELECT locale FROM content_nodes WHERE id = ?', [$nodeId]);

        if ($node === null) {
            throw QuestionRejected::because('the node does not exist');
        }

        return $node;
    }

    private function sameHash(mixed $recorded, ?string $current): bool
    {
        if ($recorded === null || $current === null) {
            return $recorded === null && $current === null;
        }

        return hash_equals((string) $recorded, $current);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
    }
}
