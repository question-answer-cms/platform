<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;

/**
 * Admin-only user, role, and permission management service (ADMIN-003, SEC-B-01, SEC-B-04).
 *
 * Enforces:
 * 1. Only authenticated, non-token `admin` sessions may view or change user access.
 * 2. Every role/permission/suspension mutation requires valid step-up re-authentication (`sudoUntil`).
 * 3. Atomic last-administrator protection: demoting or suspending the sole active admin is refused.
 * 4. Every change and denied escalation attempt is recorded in the append-only AuditLogger.
 */
final class UserRoleManagementService
{
    /**
     * @var list<string>
     */
    public const ALLOWED_ROLES = ['admin', 'editor', 'moderator', 'member'];

    private const PERMISSION_PATTERN = '/^[a-z][a-z0-9_.-]{1,63}$/';

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly UserRoleStore $store,
        private readonly AuditLogger $audit,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return list<AdminUserRecord>
     *
     * @throws RuntimeException When the actor is not an authenticated admin session.
     */
    public function listUsers(Actor $actor): array
    {
        if (!$this->isAdminSession($actor)) {
            $this->audit->record(
                action: 'admin.users.list',
                actorUserId: $actor->userId,
                targetType: 'user',
                targetId: '*',
                outcome: 'denied',
            );

            throw new RuntimeException('Administrator session is required to list users.');
        }

        return $this->store->listUsers();
    }

    /**
     * Update a user's roles, explicit permissions, and active status after verifying
     * admin privilege, step-up re-authentication, and last-administrator protection.
     *
     * @param list<string> $newRoles
     * @param list<string> $newPermissions
     *
     * @throws RuntimeException         When unauthorized, step-up is missing/expired, or last admin would be removed.
     * @throws InvalidArgumentException When target user is missing or roles/permissions are invalid.
     */
    public function updateRolesAndPermissions(
        Actor $actor,
        string $targetUserId,
        array $newRoles,
        array $newPermissions = [],
        ?bool $active = null,
    ): AdminUserRecord {
        $now = ($this->clock)();

        if (!$this->isAdminSession($actor)) {
            $this->audit->record(
                action: 'admin.user.roles.update',
                actorUserId: $actor->userId,
                targetType: 'user',
                targetId: $targetUserId,
                outcome: 'denied',
                metadata: ['reason' => 'forbidden'],
            );

            throw new RuntimeException('Administrator session is required to modify user roles.');
        }

        if (!$actor->hasValidSudo($now)) {
            $this->audit->record(
                action: 'admin.user.roles.update',
                actorUserId: $actor->userId,
                targetType: 'user',
                targetId: $targetUserId,
                outcome: 'denied',
                metadata: ['reason' => 'step_up_required'],
            );

            throw new RuntimeException('Step-up re-authentication is required for role changes.');
        }

        $normalizedRoles = $this->validateRoles($newRoles);
        $normalizedPermissions = $this->validatePermissions($newPermissions);

        return $this->store->transactional(function () use (
            $actor,
            $targetUserId,
            $normalizedRoles,
            $normalizedPermissions,
            $active,
        ): AdminUserRecord {
            $target = $this->store->findUser($targetUserId);

            if ($target === null) {
                throw new InvalidArgumentException(sprintf('Unknown user "%s".', $targetUserId));
            }

            $nextActive = $active ?? $target->active;
            $willRemainActiveAdmin = $nextActive && in_array('admin', $normalizedRoles, true);

            if ($target->isActiveAdmin() && !$willRemainActiveAdmin && $this->store->countActiveAdmins() <= 1) {
                $this->audit->record(
                    action: 'admin.user.roles.update',
                    actorUserId: $actor->userId,
                    targetType: 'user',
                    targetId: $targetUserId,
                    outcome: 'denied',
                    metadata: ['reason' => 'last_admin_protected'],
                );

                throw new RuntimeException('Cannot demote or suspend the last active administrator.');
            }

            $updated = $this->store->updateUserAccess(
                $targetUserId,
                $normalizedRoles,
                $normalizedPermissions,
                $nextActive,
            );

            $this->audit->record(
                action: 'admin.user.roles.update',
                actorUserId: $actor->userId,
                targetType: 'user',
                targetId: $targetUserId,
                outcome: 'success',
                metadata: [
                    'previous_roles' => implode(',', $target->roles),
                    'new_roles' => implode(',', $updated->roles),
                    'permissions_count' => count($updated->permissions),
                    'active' => $updated->active,
                ],
            );

            return $updated;
        });
    }

    private function isAdminSession(Actor $actor): bool
    {
        return $actor->isAuthenticated()
            && !$actor->isPendingMfa()
            && $actor->tokenScopes === null
            && $actor->hasRole('admin');
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private function validateRoles(array $roles): array
    {
        if ($roles === []) {
            throw new InvalidArgumentException('A user must have at least one role.');
        }

        $clean = [];

        foreach ($roles as $role) {
            $normalized = strtolower(trim($role));

            if (!in_array($normalized, self::ALLOWED_ROLES, true)) {
                throw new InvalidArgumentException(sprintf('Unknown role "%s".', $role));
            }

            if (!in_array($normalized, $clean, true)) {
                $clean[] = $normalized;
            }
        }

        return $clean;
    }

    /**
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    private function validatePermissions(array $permissions): array
    {
        $clean = [];

        foreach ($permissions as $permission) {
            $normalized = strtolower(trim($permission));

            if (preg_match(self::PERMISSION_PATTERN, $normalized) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid permission "%s".', $permission));
            }

            if (!in_array($normalized, $clean, true)) {
                $clean[] = $normalized;
            }
        }

        return $clean;
    }
}
