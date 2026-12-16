<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Immutable user, role, and permission view for admin user management (ADMIN-003).
 */
final readonly class AdminUserRecord
{
    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     */
    public function __construct(
        public string $userId,
        public string $handle,
        public string $displayName,
        public array $roles,
        public array $permissions = [],
        public bool $active = true,
    ) {
    }

    public function isActiveAdmin(): bool
    {
        return $this->active && in_array('admin', $this->roles, true);
    }
}
