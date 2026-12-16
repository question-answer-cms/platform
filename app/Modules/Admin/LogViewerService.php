<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Logging\Redactor;
use RuntimeException;

/**
 * Admin-only log viewer that redacts every entry on read before filtering or display
 * so no secret can ever appear or be oracle-searched (ADMIN-005, SEC-D-01).
 */
final class LogViewerService
{
    /**
     * @var list<string>
     */
    public const ALLOWED_LEVELS = ['debug', 'info', 'warning', 'error', 'critical'];

    public const MAX_LIMIT = 200;

    /**
     * @var callable(): list<array{timestamp: string, level: string, channel: string, message: string, context?: array<string, mixed>, request_id?: ?string}>
     */
    private $reader;

    /**
     * @param callable(): list<array{timestamp: string, level: string, channel: string, message: string, context?: array<string, mixed>, request_id?: ?string}> $reader
     */
    public function __construct(
        private readonly Redactor $redactor,
        callable $reader,
    ) {
        $this->reader = $reader;
    }

    /**
     * Return newest-first redacted log entries matching optional filters.
     *
     * Filtering runs strictly AFTER redaction so search queries cannot probe for
     * redacted secret values.
     *
     * @return list<RedactedLogEntry>
     *
     * @throws RuntimeException         When the actor is not an authenticated admin session.
     * @throws InvalidArgumentException When an invalid level filter is supplied.
     */
    public function listEntries(
        Actor $actor,
        ?string $level = null,
        ?string $channel = null,
        ?string $search = null,
        int $limit = 50,
    ): array {
        if (
            !$actor->isAuthenticated()
            || $actor->isPendingMfa()
            || $actor->tokenScopes !== null
            || !$actor->hasRole('admin')
        ) {
            throw new RuntimeException('Administrator session is required to view system logs.');
        }

        $normalizedLevel = null;

        if ($level !== null && trim($level) !== '') {
            $normalizedLevel = strtolower(trim($level));

            if (!in_array($normalizedLevel, self::ALLOWED_LEVELS, true)) {
                throw new InvalidArgumentException(sprintf('Invalid log level filter "%s".', $level));
            }
        }

        $normalizedChannel = $channel !== null && trim($channel) !== '' ? strtolower(trim($channel)) : null;
        $normalizedSearch = $search !== null && trim($search) !== '' ? strtolower(substr(trim($search), 0, 120)) : null;
        $boundedLimit = max(1, min(self::MAX_LIMIT, $limit));

        $rawEntries = array_reverse(($this->reader)());
        $results = [];

        foreach ($rawEntries as $raw) {
            $entryLevel = strtolower(trim($raw['level']));
            $entryChannel = trim($raw['channel']);

            if ($normalizedLevel !== null && $entryLevel !== $normalizedLevel) {
                continue;
            }

            if ($normalizedChannel !== null && strtolower($entryChannel) !== $normalizedChannel) {
                continue;
            }

            // Redact BEFORE applying search filter so secrets can never be matched or echoed.
            $redactedMessage = $this->redactor->redactString($raw['message']);
            $redactedContext = $this->redactor->redactContext($raw['context'] ?? []);
            $redactedRequestId = isset($raw['request_id'])
                ? $this->redactor->redactString($raw['request_id'])
                : null;

            if ($normalizedSearch !== null && !str_contains(strtolower($redactedMessage), $normalizedSearch)) {
                continue;
            }

            $results[] = new RedactedLogEntry(
                timestamp: $raw['timestamp'],
                level: $entryLevel,
                channel: $entryChannel,
                message: $redactedMessage,
                context: $redactedContext,
                requestId: $redactedRequestId,
            );

            if (count($results) >= $boundedLimit) {
                break;
            }
        }

        return $results;
    }
}
