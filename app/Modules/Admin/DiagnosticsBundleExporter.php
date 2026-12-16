<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Logging\Redactor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use RuntimeException;

/**
 * Exports a redacted diagnostics bundle (versions, capabilities, queue health, and
 * recent redacted log lines) for administrators after step-up re-authentication (LOG-005).
 *
 * Defense-in-depth scrubbing guarantees the bundle contains no secret, personal data
 * (emails, IPs, names), or session ID, and every download attempt is audited (SEC-D-01, SEC-B-04).
 */
final class DiagnosticsBundleExporter
{
    /**
     * @var list<string>
     */
    private const SENSITIVE_CONTEXT_KEYS = [
        'email',
        'user_email',
        'ip',
        'client_ip',
        'remote_addr',
        'session_id',
        'sid',
        'cookie',
        'phpsessid',
        'user_name',
        'full_name',
        'phone',
        'address',
        'password',
        'secret',
        'token',
        'authorization',
    ];

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optional UNIX timestamp clock for deterministic tests.
     */
    public function __construct(
        private readonly SystemHealthService $healthService,
        private readonly LogViewerService $logViewer,
        private readonly Redactor $redactor,
        private readonly AuditLogger $audit,
        private readonly string $appVersion = '0.3.0',
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Export the diagnostics JSON download after verifying admin role + step-up sudo.
     *
     * @throws RuntimeException When the actor lacks an admin session or valid step-up sudo.
     */
    public function export(Actor $actor, int $logLimit = 100): Response
    {
        $now = ($this->clock)();

        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
            || !$actor->hasValidSudo($now)
        ) {
            $this->audit->record(
                action: 'admin.diagnostics.export',
                actorUserId: $actor->userId,
                targetType: 'diagnostics',
                targetId: 'bundle',
                outcome: 'denied',
                metadata: [
                    'reason' => !$actor->hasValidSudo($now) ? 'step_up_required' : 'forbidden',
                ],
            );

            throw new RuntimeException('Step-up re-authenticated administrator session is required to export diagnostics.');
        }

        $health = $this->healthService->inspect($actor);
        $boundedLimit = max(1, min(LogViewerService::MAX_LIMIT, $logLimit));
        $entries = $this->logViewer->listEntries($actor, limit: $boundedLimit);

        $sanitizedLogs = [];

        foreach ($entries as $entry) {
            $sanitizedLogs[] = [
                'timestamp' => $entry->timestamp,
                'level' => $entry->level,
                'channel' => $entry->channel,
                'message' => $this->scrubText($entry->message),
                'context' => $this->scrubArray($entry->context),
                'request_id' => $entry->requestId !== null ? $this->scrubText($entry->requestId) : null,
            ];
        }

        $bundle = [
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'versions' => [
                'app' => $this->appVersion,
                'php' => $health->phpVersion,
            ],
            'capabilities' => [
                'extensions' => $health->extensions,
                'storage_writable' => $health->storageWritable,
            ],
            'cache' => [
                'driver' => $this->scrubText($health->cacheDriver),
                'operational' => $health->cacheOperational,
            ],
            'queue' => [
                'queued' => $health->queuedJobs,
                'failed' => $health->failedJobs,
                'runner_mode' => $this->scrubText($health->jobRunnerMode),
                'last_run_at' => $health->jobRunnerLastRunAt,
            ],
            'disk' => [
                'free_bytes' => $health->diskFreeBytes,
                'total_bytes' => $health->diskTotalBytes,
            ],
            'recent_logs' => $sanitizedLogs,
        ];

        $json = json_encode($bundle, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $finalPayload = $this->redactor->redactString($json);

        $this->audit->record(
            action: 'admin.diagnostics.export',
            actorUserId: $actor->userId,
            targetType: 'diagnostics',
            targetId: 'bundle',
            outcome: 'success',
            metadata: [
                'log_entries' => count($sanitizedLogs),
            ],
        );

        $fileName = sprintf('qa-diagnostics-%s.json', gmdate('Ymd-His', $now));

        return new Response(
            status: 200,
            body: $finalPayload,
            headers: [
                'Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => sprintf('attachment; filename="%s"', $fileName),
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function scrubText(string $value): string
    {
        $redacted = $this->redactor->redactString($value);
        $noEmails = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $redacted) ?? $redacted;
        $noIps = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[REDACTED_IP]', $noEmails) ?? $noEmails;
        $noSessions = preg_replace('/(?:PHPSESSID|qa_session|session_id|sid)\s*[=:]\s*[^\s;,&"\']+/i', '[REDACTED_SESSION]', $noIps) ?? $noIps;

        return $noSessions;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function scrubArray(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            if (in_array(strtolower($key), self::SENSITIVE_CONTEXT_KEYS, true)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }

            if (is_string($value)) {
                $clean[$key] = $this->scrubText($value);
                continue;
            }

            if (is_array($value)) {
                /** @var array<string, mixed> $nested */
                $nested = $value;
                $clean[$key] = $this->scrubArray($nested);
                continue;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }
}
