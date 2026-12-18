<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use Closure;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;
use Throwable;

/**
 * Health check endpoint reporting service status without disclosing software versions
 * or internal diagnostics to anonymous or non-admin callers (INS-005).
 *
 * - Anonymous / non-admin / pending-MFA callers receive only `{"status":"ok"}` (200)
 *   or `{"status":"degraded"}` (503).
 * - Authenticated administrators receive full subsystem check results and version info
 *   with `Cache-Control: no-store` and `Vary: Cookie`.
 * - Any probe throwing an exception fails closed to `degraded` (503).
 */
final class HealthEndpointController
{
    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param list<HealthProbe>    $probes
     * @param callable(): int|null $clock
     */
    public function __construct(
        private readonly InstallationLock $lock,
        private readonly array $probes,
        private readonly string $appVersion,
        private readonly string $phpVersion = PHP_VERSION,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function handle(Request $request): Response
    {
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return new Response(
                status: 405,
                body: '{"error":"method_not_allowed"}',
                headers: [
                    'Allow' => 'GET, HEAD',
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        $installed = $this->lock->isLocked();
        $checks = [];
        $allHealthy = $installed;

        foreach ($this->probes as $index => $probe) {
            try {
                $result = $probe->check();
            } catch (Throwable) {
                $result = new HealthCheckResult(
                    name: 'probe_' . $index,
                    healthy: false,
                    detail: 'Health probe threw an unexpected exception.',
                );
            }

            if (!$result->healthy) {
                $allHealthy = false;
            }

            $checks[] = [
                'name' => $result->name,
                'status' => $result->healthy ? 'ok' : 'fail',
                'detail' => $result->detail,
            ];
        }

        $status = $allHealthy ? 200 : 503;
        $statusLabel = $allHealthy ? 'ok' : 'degraded';
        $isAdmin = $this->isAuthenticatedAdmin($request);

        if ($isAdmin) {
            $payload = [
                'status' => $statusLabel,
                'installed' => $installed,
                'versions' => [
                    'app' => $this->appVersion,
                    'php' => $this->phpVersion,
                ],
                'checks' => $checks,
                'checked_at' => gmdate('c', ($this->clock)()),
            ];
        } else {
            $payload = [
                'status' => $statusLabel,
            ];
        }

        $body = $request->method === 'HEAD'
            ? ''
            : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];

        if ($isAdmin) {
            $headers['Vary'] = 'Cookie';
        }

        return new Response($status, $body, $headers);
    }

    private function isAuthenticatedAdmin(Request $request): bool
    {
        $actor = $request->attribute('actor');

        return $actor instanceof Actor
            && $actor->isAuthenticated()
            && $actor->hasRole('admin');
    }
}
