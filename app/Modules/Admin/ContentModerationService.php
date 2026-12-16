<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Content\Visibility;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;

/**
 * Content management and moderation service for administrators and moderators (ADMIN-002).
 *
 * Enforces:
 * 1. Only authenticated, non-token sessions with `admin`, `moderator`, or `editor` role may
 *    list, filter, edit, hide, restore, or bulk-moderate content.
 * 2. Every mutation requires an explicit non-empty moderation reason and writes an append-only
 *    AuditLogger entry.
 * 3. Destructive bulk actions (`hide`, `delete`) require both explicit confirmation and valid
 *    step-up re-authentication (`Actor::hasValidSudo`).
 * 4. Denied authorization, confirmation, and step-up attempts are audited fail-closed.
 */
final class ContentModerationService
{
    /**
     * @var list<string>
     */
    public const MODERATOR_ROLES = ['admin', 'moderator', 'editor'];

    /**
     * @var list<string>
     */
    public const BULK_ACTIONS = ['hide', 'restore', 'delete'];

    /**
     * @var list<string>
     */
    public const DESTRUCTIVE_BULK_ACTIONS = ['hide', 'delete'];

    private const MAX_REASON_LENGTH = 500;
    private const MAX_BULK_BATCH = 100;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly ContentModerationStore $store,
        private readonly AuditLogger $audit,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return list<ModerationContentItem>
     *
     * @throws RuntimeException When the actor lacks moderator/admin session privileges.
     */
    public function listContent(Actor $actor, ?ContentFilter $filter = null): array
    {
        $this->assertModeratorSession($actor, 'admin.content.list', '*');

        return $this->store->list($filter ?? new ContentFilter());
    }

    /**
     * Edit a content item's title and body with an audited moderation reason.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When inputs are invalid or content does not exist.
     */
    public function editContent(
        Actor $actor,
        string $contentId,
        string $title,
        string $body,
        string $reason,
    ): ModerationContentItem {
        $this->assertModeratorSession($actor, 'admin.content.edit', $contentId);
        $cleanReason = $this->validateReason($reason);
        $cleanTitle = trim($title);
        $cleanBody = trim($body);

        if ($cleanTitle === '' || $cleanBody === '') {
            throw new InvalidArgumentException('Edited content title and body must not be empty.');
        }

        $now = ($this->clock)();

        return $this->store->transactional(function () use (
            $actor,
            $contentId,
            $cleanTitle,
            $cleanBody,
            $cleanReason,
            $now,
        ): ModerationContentItem {
            $existing = $this->requireContent($contentId);
            $updated = $this->store->updateContent($contentId, $cleanTitle, $cleanBody, $now);

            $this->audit->record(
                action: 'admin.content.edit',
                actorUserId: $actor->userId,
                targetType: 'content',
                targetId: $contentId,
                outcome: 'success',
                metadata: [
                    'reason' => $cleanReason,
                    'content_type' => $existing->type,
                    'previous_title' => $existing->title,
                ],
            );

            return $updated;
        });
    }

    /**
     * Hide a content item (moves visibility to MODERATED) with an audited reason.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When reason is empty or content does not exist.
     */
    public function hideContent(Actor $actor, string $contentId, string $reason): ModerationContentItem
    {
        return $this->changeVisibility($actor, $contentId, Visibility::MODERATED, 'admin.content.hide', $reason);
    }

    /**
     * Restore a hidden/deleted content item back to PUBLIC visibility with an audited reason.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When reason is empty or content does not exist.
     */
    public function restoreContent(Actor $actor, string $contentId, string $reason): ModerationContentItem
    {
        return $this->changeVisibility($actor, $contentId, Visibility::PUBLIC, 'admin.content.restore', $reason);
    }

    /**
     * Apply a bulk moderation action (`hide`, `restore`, `delete`) with an audited reason.
     * Destructive bulk actions (`hide`, `delete`) require explicit confirmation and valid step-up sudo.
     *
     * @param list<string> $contentIds
     *
     * @throws RuntimeException         When unauthorized, unconfirmed, or step-up is missing/expired.
     * @throws InvalidArgumentException When action, reason, or content ID list is invalid.
     */
    public function bulkModerate(
        Actor $actor,
        array $contentIds,
        string $action,
        string $reason,
        bool $confirmed = false,
    ): BulkModerationResult {
        $auditAction = 'admin.content.bulk.' . $action;
        $this->assertModeratorSession($actor, $auditAction, '*');

        if (!in_array($action, self::BULK_ACTIONS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown bulk moderation action "%s".', $action));
        }

        $cleanReason = $this->validateReason($reason);
        $uniqueIds = $this->normalizeIds($contentIds);
        $now = ($this->clock)();

        if (in_array($action, self::DESTRUCTIVE_BULK_ACTIONS, true)) {
            if (!$confirmed) {
                $this->audit->record(
                    action: $auditAction,
                    actorUserId: $actor->userId,
                    targetType: 'content',
                    targetId: implode(',', $uniqueIds),
                    outcome: 'denied',
                    metadata: [
                        'reason' => 'confirmation_required',
                        'moderation_reason' => $cleanReason,
                        'requested_count' => count($uniqueIds),
                    ],
                );

                throw new RuntimeException('Explicit confirmation is required for destructive bulk moderation.');
            }

            if (!$actor->hasValidSudo($now)) {
                $this->audit->record(
                    action: $auditAction,
                    actorUserId: $actor->userId,
                    targetType: 'content',
                    targetId: implode(',', $uniqueIds),
                    outcome: 'denied',
                    metadata: [
                        'reason' => 'step_up_required',
                        'moderation_reason' => $cleanReason,
                        'requested_count' => count($uniqueIds),
                    ],
                );

                throw new RuntimeException('Step-up re-authentication is required for destructive bulk moderation.');
            }
        }

        $targetVisibility = match ($action) {
            'hide' => Visibility::MODERATED,
            'restore' => Visibility::PUBLIC,
            'delete' => Visibility::DELETED,
        };

        return $this->store->transactional(function () use (
            $actor,
            $uniqueIds,
            $action,
            $auditAction,
            $targetVisibility,
            $cleanReason,
            $now,
        ): BulkModerationResult {
            $affected = [];
            $skipped = [];

            foreach ($uniqueIds as $id) {
                $existing = $this->store->findById($id);

                if ($existing === null) {
                    $skipped[] = $id;
                    continue;
                }

                $this->store->setVisibility($id, $targetVisibility, $now);
                $affected[] = $id;

                $this->audit->record(
                    action: 'admin.content.' . $action,
                    actorUserId: $actor->userId,
                    targetType: 'content',
                    targetId: $id,
                    outcome: 'success',
                    metadata: [
                        'reason' => $cleanReason,
                        'bulk' => true,
                        'previous_visibility' => $existing->visibility->value,
                        'new_visibility' => $targetVisibility->value,
                    ],
                );
            }

            $this->audit->record(
                action: $auditAction,
                actorUserId: $actor->userId,
                targetType: 'content',
                targetId: implode(',', $affected),
                outcome: 'success',
                metadata: [
                    'reason' => $cleanReason,
                    'affected_count' => count($affected),
                    'skipped_count' => count($skipped),
                ],
            );

            return new BulkModerationResult($action, $affected, $skipped);
        });
    }

    private function changeVisibility(
        Actor $actor,
        string $contentId,
        Visibility $targetVisibility,
        string $auditAction,
        string $reason,
    ): ModerationContentItem {
        $this->assertModeratorSession($actor, $auditAction, $contentId);
        $cleanReason = $this->validateReason($reason);
        $now = ($this->clock)();

        return $this->store->transactional(function () use (
            $actor,
            $contentId,
            $targetVisibility,
            $auditAction,
            $cleanReason,
            $now,
        ): ModerationContentItem {
            $existing = $this->requireContent($contentId);
            $updated = $this->store->setVisibility($contentId, $targetVisibility, $now);

            $this->audit->record(
                action: $auditAction,
                actorUserId: $actor->userId,
                targetType: 'content',
                targetId: $contentId,
                outcome: 'success',
                metadata: [
                    'reason' => $cleanReason,
                    'previous_visibility' => $existing->visibility->value,
                    'new_visibility' => $targetVisibility->value,
                ],
            );

            return $updated;
        });
    }

    private function assertModeratorSession(Actor $actor, string $action, string $targetId): void
    {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || array_intersect($actor->roles, self::MODERATOR_ROLES) === []
        ) {
            $this->audit->record(
                action: $action,
                actorUserId: $actor->userId,
                targetType: 'content',
                targetId: $targetId,
                outcome: 'denied',
                metadata: ['reason' => 'forbidden'],
            );

            throw new RuntimeException('Moderator or administrator session is required.');
        }
    }

    private function requireContent(string $contentId): ModerationContentItem
    {
        $item = $this->store->findById($contentId);

        if ($item === null) {
            throw new InvalidArgumentException(sprintf('Content item "%s" does not exist.', $contentId));
        }

        return $item;
    }

    private function validateReason(string $reason): string
    {
        $clean = trim($reason);

        if ($clean === '') {
            throw new InvalidArgumentException('A moderation reason is required.');
        }

        if (strlen($clean) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Moderation reason exceeds maximum length.');
        }

        return $clean;
    }

    /**
     * @param list<string> $contentIds
     *
     * @return list<string>
     */
    private function normalizeIds(array $contentIds): array
    {
        $unique = [];

        foreach ($contentIds as $id) {
            $trimmed = trim($id);

            if ($trimmed !== '' && !in_array($trimmed, $unique, true)) {
                $unique[] = $trimmed;
            }
        }

        if ($unique === []) {
            throw new InvalidArgumentException('At least one content ID is required for bulk moderation.');
        }

        if (count($unique) > self::MAX_BULK_BATCH) {
            throw new InvalidArgumentException('Bulk moderation batch exceeds maximum size.');
        }

        return $unique;
    }
}
