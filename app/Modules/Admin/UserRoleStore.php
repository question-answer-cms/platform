<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Persistence boundary for admin user, role, and permission management (ADMIN-003).
 */
interface UserRoleStore
{
    public function findUser(string $userId): ?AdminUserRecord;

    /**
     * @return list<AdminUserRecord>
     */
    public function listUsers(): array;

    public function countActiveAdmins(): int;

    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     */
    public function updateUserAccess(
        string $userId,
        array $roles,
        array $permissions,
        bool $active,
    ): AdminUserRecord;

    /**
     * Execute a mutation atomically so concurrent role changes cannot violate last-admin protection.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function transactional(callable $callback): mixed;
}
