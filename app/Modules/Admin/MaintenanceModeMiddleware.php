<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Middleware;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * Enforces site-wide maintenance mode (ADMIN-006).
 *
 * When maintenance mode is enabled, authenticated non-token `admin` sessions continue to reach
 * the application so administrators can operate and disable maintenance mode; every other caller
 * receives HTTP 503 Service Unavailable with a Retry-After header and no-store cache headers.
 */
final class MaintenanceModeMiddleware implements Middleware
{
    public function __construct(
        private readonly PrivacyAndMaintenanceStore $store,
    ) {
    }

    public function process(Request $request, callable $next): Response
    {
        $state = $this->store->getMaintenanceState();

        if (!$state->enabled) {
            return $next($request);
        }

        $actor = $request->attribute('actor');

        if (
            $actor instanceof Actor
            && $actor->isAuthenticated()
            && !$actor->isPendingMfa()
            && $actor->tokenScopes === null
            && $actor->hasRole('admin')
        ) {
            return $next($request);
        }

        return new Response(
            status: 503,
            body: $state->message,
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Retry-After' => (string) max(1, $state->retryAfterSeconds),
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
