<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * The events the application records, named once.
 *
 * Each method exists so a caller cannot invent its own metadata shape: the fields are chosen here,
 * together, which is what makes the trail queryable and comparable across features.
 */
final class SecurityAudit
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {
    }

    public function loginSucceeded(string $userId, string $method = 'password'): void
    {
        $this->audit->record(
            AuditActions::LOGIN_SUCCEEDED,
            $userId,
            'user',
            $userId,
            'success',
            ['method' => $method],
        );
    }

    /**
     * A failed login records **the submitted identifier's digest, never the identifier**, and never
     * the password. Recording the address would turn the audit table into a list of every address
     * someone mistyped, which is a privacy problem and a phisher's address book.
     */
    public function loginFailed(string $identifier): void
    {
        $this->audit->record(
            AuditActions::LOGIN_FAILED,
            null,
            'user',
            '',
            'failure',
            ['identifier_hash' => hash('sha256', strtolower(trim($identifier)))],
        );
    }

    public function logout(string $userId): void
    {
        $this->audit->record(AuditActions::LOGOUT, $userId, 'user', $userId, 'success');
    }

    public function mfaSucceeded(string $userId): void
    {
        $this->audit->record(AuditActions::MFA_SUCCEEDED, $userId, 'user', $userId, 'success');
    }

    public function mfaFailed(string $userId): void
    {
        $this->audit->record(AuditActions::MFA_FAILED, $userId, 'user', $userId, 'failure');
    }

    public function recoveryCodeUsed(string $userId): void
    {
        $this->audit->record(AuditActions::RECOVERY_CODE_USED, $userId, 'user', $userId, 'success');
    }

    public function passwordChanged(string $userId, ?string $changedBy = null): void
    {
        $this->audit->record(
            AuditActions::PASSWORD_CHANGED,
            $changedBy ?? $userId,
            'user',
            $userId,
            'success',
        );
    }

    /**
     * @param list<string> $roles
     */
    public function permissionChanged(string $actorId, string $targetUserId, array $roles): void
    {
        $this->audit->record(
            AuditActions::PERMISSION_CHANGED,
            $actorId,
            'user',
            $targetUserId,
            'success',
            // Role names are not secrets and are the whole point of the row.
            ['roles' => implode(',', $roles)],
        );
    }

    public function roleAssigned(string $actorId, string $targetUserId, string $role): void
    {
        $this->audit->record(
            AuditActions::ROLE_ASSIGNED,
            $actorId,
            'user',
            $targetUserId,
            'success',
            ['role' => $role],
        );
    }

    /**
     * @param array<string, scalar|null> $changes
     */
    public function settingsChanged(string $actorId, array $changes): void
    {
        $this->audit->record(
            AuditActions::SETTINGS_CHANGED,
            $actorId,
            'settings',
            '',
            'success',
            $changes,
        );
    }
}
