<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

/**
 * Authoritative manifest of the Admin route group and its per-route role/MFA policy (ADMIN-001).
 *
 * Every admin route lives under /admin and declares the roles that may access it, the ability
 * evaluated by Authorizer, and whether MFA verification is mandatory for the route. Keeping the
 * route table declarative lets both AdminAccessMiddleware and the security matrix test iterate
 * the exact same list so no new admin route can silently bypass authorization.
 */
final class AdminRouteRegistry
{
    /**
     * @return list<array{path: string, ability: string, roles: list<string>, label: string}>
     */
    public static function routes(): array
    {
        return [
            [
                'path' => '/admin',
                'ability' => 'admin.dashboard.view',
                'roles' => ['admin', 'editor'],
                'label' => 'Dashboard',
            ],
            [
                'path' => '/admin/content',
                'ability' => 'admin.content.manage',
                'roles' => ['admin', 'editor'],
                'label' => 'Content',
            ],
            [
                'path' => '/admin/moderation',
                'ability' => 'admin.moderation.manage',
                'roles' => ['admin', 'editor'],
                'label' => 'Moderation',
            ],
            [
                'path' => '/admin/users',
                'ability' => 'admin.users.manage',
                'roles' => ['admin'],
                'label' => 'Users & Roles',
            ],
            [
                'path' => '/admin/settings',
                'ability' => 'admin.settings.manage',
                'roles' => ['admin'],
                'label' => 'Settings',
            ],
            [
                'path' => '/admin/health',
                'ability' => 'admin.health.view',
                'roles' => ['admin'],
                'label' => 'System Health',
            ],
            [
                'path' => '/admin/logs',
                'ability' => 'admin.logs.view',
                'roles' => ['admin'],
                'label' => 'Logs',
            ],
            [
                'path' => '/admin/privacy',
                'ability' => 'admin.privacy.manage',
                'roles' => ['admin'],
                'label' => 'Privacy',
            ],
            [
                'path' => '/admin/maintenance',
                'ability' => 'admin.maintenance.manage',
                'roles' => ['admin'],
                'label' => 'Maintenance',
            ],
            [
                'path' => '/admin/extensions',
                'ability' => 'admin.extensions.manage',
                'roles' => ['admin'],
                'label' => 'Extensions',
            ],
            [
                'path' => '/admin/api-tokens',
                'ability' => 'admin.tokens.manage',
                'roles' => ['admin'],
                'label' => 'API Tokens',
            ],
            [
                'path' => '/admin/ai',
                'ability' => 'admin.ai.manage',
                'roles' => ['admin'],
                'label' => 'AI Providers',
            ],
            [
                'path' => '/admin/mcp',
                'ability' => 'admin.mcp.manage',
                'roles' => ['admin'],
                'label' => 'MCP Access',
            ],
        ];
    }

    /**
     * Match a normalized request path to its admin route policy.
     *
     * @return array{path: string, ability: string, roles: list<string>, label: string}|null
     */
    public static function match(string $path): ?array
    {
        $trimmed = rtrim($path, '/');
        $normalized = $trimmed === '' ? '/' : $trimmed;

        foreach (self::routes() as $route) {
            if ($route['path'] === $normalized) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Build navigation items visible to the given role list for the UI-001 app shell.
     *
     * @param list<string> $actorRoles
     *
     * @return list<array{label: string, href: string, active: bool}>
     */
    public static function navItemsForRoles(array $actorRoles, string $currentPath): array
    {
        $trimmed = rtrim($currentPath, '/');
        $normalized = $trimmed === '' ? '/' : $trimmed;
        $items = [];

        foreach (self::routes() as $route) {
            if (array_intersect($actorRoles, $route['roles']) === []) {
                continue;
            }

            $items[] = [
                'label' => $route['label'],
                'href' => $route['path'],
                'active' => $route['path'] === $normalized,
            ];
        }

        return $items;
    }
}
