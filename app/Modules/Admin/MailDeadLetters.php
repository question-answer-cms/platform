<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Admin;

use QuestionAnswer\Contracts\Database\Connection;

/**
 * Dead-letter visibility for mail jobs.
 *
 * The job payload holds the sealed message envelope, which is never selected here — so no reset link
 * or recipient address can appear in the admin view. `last_error` is selected because an operator needs
 * it, and redacted because an error string can contain anything, including a URL with a token in it.
 */
final class MailDeadLetters
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<array{id: string, queue: string, attempts: int, failedAt: string, lastError: string}>
     */
    public function list(int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));

        $rows = $this->connection->fetchAll(
            "SELECT id, queue, attempts, failed_at, last_error FROM jobs "
            . "WHERE type = 'mail.deliver' AND failed_at IS NOT NULL "
            . 'ORDER BY id DESC LIMIT ' . $limit
        );

        $out = [];

        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'queue' => (string) $row['queue'],
                'attempts' => (int) $row['attempts'],
                'failedAt' => (string) $row['failed_at'],
                'lastError' => $this->redact((string) ($row['last_error'] ?? '')),
            ];
        }

        return $out;
    }

    public function count(): int
    {
        $row = $this->connection->fetchOne(
            "SELECT COUNT(*) AS total FROM jobs WHERE type = 'mail.deliver' AND failed_at IS NOT NULL"
        );

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Redact token-like query values and any email addresses from the error text.
     */
    public function redact(string $text): string
    {
        $redacted = preg_replace(
            '/\b(token|key|code|signature|sig|reset|verify)=[^&\s]+/i',
            '$1=[REDACTED]',
            $text
        ) ?? $text;

        $redacted = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[address]', $redacted) ?? $redacted;

        return strlen($redacted) > 300 ? substr($redacted, 0, 300) . '…' : $redacted;
    }
}
