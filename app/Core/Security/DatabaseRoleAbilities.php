<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Role abilities from the `roles`, `permissions` and `role_permission` tables.
 *
 * One query per call rather than a cache: an authorizer is instantiated per request, the result is a
 * handful of rows, and a stale permission cache is a security bug in a way a database round trip is
 * not. A deployment that needs the cache can wrap this implementation.
 */
final class DatabaseRoleAbilities implements RoleAbilities
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function abilitiesFor(array $roles): array
    {
        if ($roles === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($roles), '?'));

        // `permissions` stores the ability in `key`, and roles are identified by `key` — both are
        // utf8mb4_bin, so the comparison is exact rather than collation-dependent.
        $rows = $this->connection->fetchAll(
            'SELECT DISTINCT p.`key` AS ability FROM permissions p '
            . 'INNER JOIN role_permission rp ON rp.permission_id = p.id '
            . 'INNER JOIN roles r ON r.id = rp.role_id '
            . 'WHERE r.`key` IN (' . $placeholders . ')',
            $roles
        );

        $abilities = [];

        foreach ($rows as $row) {
            if (isset($row['ability']) && is_string($row['ability'])) {
                $abilities[] = $row['ability'];
            }
        }

        sort($abilities);

        return $abilities;
    }
}
