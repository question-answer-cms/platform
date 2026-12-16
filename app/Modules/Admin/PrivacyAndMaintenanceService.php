<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Cache\TaggedCache;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;

/**
 * Administrator-only privacy request handling and site maintenance service (ADMIN-006).
 *
 * Enforces:
 * 1. Only authenticated, non-token `admin` sessions may execute privacy or maintenance actions.
 * 2. Every action (privacy export, privacy deletion, maintenance mode toggle, tag cache
 *    invalidation, failed job retry) and every denied attempt is recorded in AuditLogger.
 * 3. Irreversible privacy deletion requires explicit confirmation and valid step-up sudo.
 */
final class PrivacyAndMaintenanceService
{
    private const MIN_RETRY_AFTER = 60;
    private const MAX_RETRY_AFTER = 86400;
    private const TAG_PATTERN = '/^[a-z0-9:._-]{1,128}$/';

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly PrivacyAndMaintenanceStore $store,
        private readonly TaggedCache $cache,
        private readonly AuditLogger $audit,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return list<PrivacyRequestRecord>
     *
     * @throws RuntimeException When the actor is not an authenticated admin session.
     */
    public function listPrivacyRequests(Actor $actor, ?string $status = null): array
    {
        $this->assertAdminSession($actor, 'admin.privacy.list', '*');

        return $this->store->listPrivacyRequests($status);
    }

    /**
     * Fulfill a pending privacy data export request and audit the action.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When the request does not exist, is not an export, or is not pending.
     */
    public function processPrivacyExport(Actor $actor, string $requestId): PrivacyRequestRecord
    {
        $this->assertAdminSession($actor, 'admin.privacy.export', $requestId);
        $request = $this->requirePendingRequest($requestId, 'export');
        $now = ($this->clock)();
        $completed = $this->store->completePrivacyExport($requestId, (string) $actor->userId, $now);

        $this->audit->record(
            action: 'admin.privacy.export',
            actorUserId: $actor->userId,
            targetType: 'privacy_request',
            targetId: $requestId,
            outcome: 'success',
            metadata: [
                'subject_user_id' => $request->userId,
                'artifact_ref' => $completed->artifactRef,
            ],
        );

        return $completed;
    }

    /**
     * Fulfill a pending privacy deletion request after verifying explicit confirmation and step-up sudo.
     *
     * @throws RuntimeException         When unauthorized, unconfirmed, or step-up is missing/expired.
     * @throws InvalidArgumentException When the request does not exist, is not a deletion, or is not pending.
     */
    public function processPrivacyDeletion(
        Actor $actor,
        string $requestId,
        bool $confirmed = false,
    ): PrivacyRequestRecord {
        $this->assertAdminSession($actor, 'admin.privacy.deletion', $requestId);
        $now = ($this->clock)();

        if (!$confirmed) {
            $this->audit->record(
                action: 'admin.privacy.deletion',
                actorUserId: $actor->userId,
                targetType: 'privacy_request',
                targetId: $requestId,
                outcome: 'denied',
                metadata: ['reason' => 'confirmation_required'],
            );

            throw new RuntimeException('Explicit confirmation is required for privacy deletion.');
        }

        if (!$actor->hasValidSudo($now)) {
            $this->audit->record(
                action: 'admin.privacy.deletion',
                actorUserId: $actor->userId,
                targetType: 'privacy_request',
                targetId: $requestId,
                outcome: 'denied',
                metadata: ['reason' => 'step_up_required'],
            );

            throw new RuntimeException('Step-up re-authentication is required for privacy deletion.');
        }

        $request = $this->requirePendingRequest($requestId, 'deletion');
        $completed = $this->store->completePrivacyDeletion($requestId, (string) $actor->userId, $now);

        $this->audit->record(
            action: 'admin.privacy.deletion',
            actorUserId: $actor->userId,
            targetType: 'privacy_request',
            targetId: $requestId,
            outcome: 'success',
            metadata: [
                'subject_user_id' => $request->userId,
            ],
        );

        return $completed;
    }

    /**
     * Toggle maintenance mode with a bounded Retry-After duration and audit the change.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When retryAfterSeconds is out of range or message is empty.
     */
    public function setMaintenanceMode(
        Actor $actor,
        bool $enabled,
        int $retryAfterSeconds = 300,
        string $message = 'Scheduled maintenance in progress.',
    ): MaintenanceState {
        $this->assertAdminSession($actor, 'admin.maintenance.mode', 'site');

        if ($retryAfterSeconds < self::MIN_RETRY_AFTER || $retryAfterSeconds > self::MAX_RETRY_AFTER) {
            throw new InvalidArgumentException('Retry-After must be between 60 and 86400 seconds.');
        }

        $cleanMessage = trim($message);

        if ($cleanMessage === '') {
            throw new InvalidArgumentException('Maintenance message must not be empty.');
        }

        $now = ($this->clock)();
        $state = $this->store->setMaintenanceState(new MaintenanceState(
            enabled: $enabled,
            retryAfterSeconds: $retryAfterSeconds,
            message: $cleanMessage,
            updatedAt: $now,
            updatedBy: $actor->userId,
        ));

        $this->audit->record(
            action: 'admin.maintenance.mode',
            actorUserId: $actor->userId,
            targetType: 'maintenance',
            targetId: 'site',
            outcome: 'success',
            metadata: [
                'enabled' => $enabled,
                'retry_after_seconds' => $retryAfterSeconds,
            ],
        );

        return $state;
    }

    /**
     * Invalidate one or more cache tags surgically and audit the operation.
     *
     * @param list<string> $tags
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When tags are empty or contain invalid characters.
     */
    public function invalidateCacheTags(Actor $actor, array $tags): int
    {
        $this->assertAdminSession($actor, 'admin.maintenance.cache.invalidate', 'cache');

        $normalized = [];

        foreach ($tags as $tag) {
            $clean = trim($tag);

            if (preg_match(self::TAG_PATTERN, $clean) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid cache tag "%s".', $tag));
            }

            if (!in_array($clean, $normalized, true)) {
                $normalized[] = $clean;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('At least one cache tag is required.');
        }

        $this->cache->invalidateTags($normalized);

        $this->audit->record(
            action: 'admin.maintenance.cache.invalidate',
            actorUserId: $actor->userId,
            targetType: 'cache',
            targetId: implode(',', $normalized),
            outcome: 'success',
            metadata: [
                'tag_count' => count($normalized),
            ],
        );

        return count($normalized);
    }

    /**
     * Retry a failed background job by ID and audit the operation.
     *
     * @throws RuntimeException         When unauthorized.
     * @throws InvalidArgumentException When the job ID is empty or does not exist.
     */
    public function retryJob(Actor $actor, string $jobId): void
    {
        $this->assertAdminSession($actor, 'admin.maintenance.job.retry', $jobId);
        $cleanId = trim($jobId);

        if ($cleanId === '') {
            throw new InvalidArgumentException('Job ID must not be empty.');
        }

        if (!$this->store->retryFailedJob($cleanId)) {
            throw new InvalidArgumentException(sprintf('Failed job "%s" was not found.', $cleanId));
        }

        $this->audit->record(
            action: 'admin.maintenance.job.retry',
            actorUserId: $actor->userId,
            targetType: 'job',
            targetId: $cleanId,
            outcome: 'success',
        );
    }

    private function requirePendingRequest(string $requestId, string $expectedType): PrivacyRequestRecord
    {
        $request = $this->store->findPrivacyRequest($requestId);

        if ($request === null) {
            throw new InvalidArgumentException(sprintf('Privacy request "%s" does not exist.', $requestId));
        }

        if ($request->type !== $expectedType) {
            throw new InvalidArgumentException(sprintf('Privacy request "%s" is not a %s request.', $requestId, $expectedType));
        }

        if ($request->status !== 'pending') {
            throw new InvalidArgumentException(sprintf('Privacy request "%s" is not pending.', $requestId));
        }

        return $request;
    }

    private function assertAdminSession(Actor $actor, string $action, string $targetId): void
    {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
        ) {
            $this->audit->record(
                action: $action,
                actorUserId: $actor->userId,
                targetType: 'admin',
                targetId: $targetId,
                outcome: 'denied',
                metadata: ['reason' => 'forbidden'],
            );

            throw new RuntimeException('Administrator session is required.');
        }
    }
}
