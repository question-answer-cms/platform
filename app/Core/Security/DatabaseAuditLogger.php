<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use JsonException;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Core\Logging\SecretRedactor;
use RuntimeException;

/**
 * The append-only audit writer.
 *
 * Three properties matter more than the insert:
 *
 * 1. **Append-only by construction.** There is no update or delete method, and the class exposes none
 *    through injection: a writer that can rewrite history is not an audit trail.
 * 2. **Redaction before storage.** Metadata passes through `SecretRedactor`, and only scalars are
 *    accepted, so an object or an array cannot smuggle a payload past the redactor.
 * 3. **Addresses are hashed.** `ip_hash` is a keyed hash, so a row can be correlated with other rows
 *    from the same source without the table becoming a list of visitors' addresses.
 */
final class DatabaseAuditLogger implements AuditLogger
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SecretRedactor $redactor = new SecretRedactor(),
        private readonly string $ipHashKey = '',
        private readonly ?string $requestId = null,
        private readonly ?string $clientIp = null,
    ) {
    }

    public function record(
        string $action,
        ?string $actorUserId,
        string $targetType,
        string $targetId,
        string $outcome = 'success',
        array $metadata = [],
    ): void {
        if (preg_match('/^[a-z][a-z0-9_.]*$/', $action) !== 1) {
            throw new RuntimeException('Audit action names are lowercase, dotted identifiers.');
        }

        // `target_id` is a BIGINT. A non-numeric target (a settings scope, an ability name) is kept in
        // the metadata rather than being coerced into the key column, where it would either fail or
        // silently become 0.
        $numericTarget = ctype_digit($targetId) ? $targetId : null;

        $details = [
            'outcome' => $outcome,
            'metadata' => $this->redactor->redactContext($this->scalarsOnly($metadata)),
        ];

        if ($targetId !== '' && $numericTarget === null) {
            $details['target'] = $targetId;
        }

        try {
            $encoded = json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            throw new RuntimeException('The audit metadata could not be encoded.');
        }

        $this->connection->execute(
            'INSERT INTO audit_events (id, occurred_at, actor_id, action, target_type, target_id, request_id, ip_hash, details) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                // The released table has no AUTO_INCREMENT, so the writer supplies the key. A 62-bit
                // random value keeps ids unguessable, which matters for a table an operator may export.
                random_int(1, 2 ** 62),
                gmdate('Y-m-d H:i:s'),
                $actorUserId,
                $action,
                $targetType === '' ? null : $targetType,
                $numericTarget,
                $this->requestId,
                $this->ipHash(),
                $encoded,
            ]
        );
    }

    /**
     * Only scalars reach the redactor: an array value could hold a structured secret the key pattern
     * does not recognise.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, string|int|float|bool|null>
     */
    private function scalarsOnly(array $metadata): array
    {
        $scalars = [];

        foreach ($metadata as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $scalars[(string) $key] = $value;

                continue;
            }

            // Anything structured is dropped rather than serialised: the audit row says that a value
            // existed without reproducing it.
            $scalars[(string) $key] = '[omitted]';
        }

        return $scalars;
    }

    private function ipHash(): ?string
    {
        if ($this->clientIp === null || $this->clientIp === '') {
            return null;
        }

        return hash_hmac('sha256', $this->clientIp, $this->ipHashKey, true);
    }
}
