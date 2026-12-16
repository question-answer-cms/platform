<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Fail-closed guard for the /admin route group (ADMIN-001, SEC-A-02, SEC-B-01).
 *
 * Enforces five checks in order before any admin handler executes:
 * 1. Authenticated human session (anonymous and pending_mfa are refused with 401).
 * 2. No API/MCP bearer tokens on the interactive admin surface (403).
 * 3. Route-level role policy (admin/editor on shared routes; admin-only on privileged routes).
 * 4. MFA verification whenever the actor holds a role in $mfaRequiredRoles (default: admin).
 * 5. Central Authorizer check when configured.
 *
 * Every response (allowed or denied) carries Cache-Control: no-store, private and
 * X-Content-Type-Options: nosniff so admin output never enters a shared cache.
 */
final class AdminAccessMiddleware implements Middleware
{
    /**
     * @param list<string> $mfaRequiredRoles Roles for which MFA verification is mandatory.
     */
    public function __construct(
        private readonly ?Authorizer $authorizer = null,
        private readonly array $mfaRequiredRoles = ['admin'],
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $actor = $request->attribute('actor');

        if (!$actor instanceof Actor || !$actor->isAuthenticated() || $actor->isPendingMfa()) {
            return $this->deny(401, 'Authentication required.');
        }

        if ($actor->tokenScopes !== null) {
            return $this->deny(403, 'Token access is not permitted on admin routes.');
        }

        $route = AdminRouteRegistry::match($request->path);

        if ($route === null) {
            return $this->deny(403, 'Unknown admin route.');
        }

        if (array_intersect($actor->roles, $route['roles']) === []) {
            return $this->deny(403, 'Insufficient role for this admin route.');
        }

        if ($this->requiresMfa($actor) && $request->attribute('mfa_verified') !== true) {
            return $this->deny(403, 'Multi-factor authentication is required for this role.');
        }

        if ($this->authorizer !== null && !$this->authorizer->allows($actor, $route['ability'], 'admin')) {
            return $this->deny(403, 'Forbidden.');
        }

        $response = $next($request);

        return $response
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function requiresMfa(Actor $actor): bool
    {
        return array_intersect($actor->roles, $this->mfaRequiredRoles) !== [];
    }

    private function deny(int $status, string $message): Response
    {
        return new Response(
            status: $status,
            body: $message,
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
