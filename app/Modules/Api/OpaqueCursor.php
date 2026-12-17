<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use JsonException;

/**
 * Opaque URL-safe keyset pagination cursor for /api/v1 list endpoints (API-003).
 */
final readonly class OpaqueCursor
{
    private const MAX_CURSOR_LENGTH = 512;

    public function __construct(
        public string $sortKey,
        public string $id,
    ) {
    }

    public function encode(): string
    {
        $json = json_encode(
            ['v' => 1, 's' => $this->sortKey, 'i' => $this->id],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Decode an opaque cursor or fail closed with an RFC 9457 400 ProblemDocument.
     *
     * @throws ApiProblemException When the cursor is malformed, tampered, or oversized.
     */
    public static function decode(string $raw, ?string $instance = null): self
    {
        $trimmed = trim($raw);

        if (
            $trimmed === ''
            || strlen($trimmed) > self::MAX_CURSOR_LENGTH
            || preg_match('/^[A-Za-z0-9_-]+$/', $trimmed) !== 1
        ) {
            throw self::invalidCursor($instance);
        }

        $padded = strtr($trimmed, '-_', '+/');
        $mod = strlen($padded) % 4;

        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decodedBytes = base64_decode($padded, true);

        if (!is_string($decodedBytes)) {
            throw self::invalidCursor($instance);
        }

        try {
            $payload = json_decode($decodedBytes, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalidCursor($instance);
        }

        if (
            !is_array($payload)
            || ($payload['v'] ?? null) !== 1
            || !is_string($payload['s'] ?? null)
            || !is_string($payload['i'] ?? null)
            || trim($payload['s']) === ''
            || trim($payload['i']) === ''
        ) {
            throw self::invalidCursor($instance);
        }

        return new self($payload['s'], $payload['i']);
    }

    private static function invalidCursor(?string $instance): ApiProblemException
    {
        return new ApiProblemException(
            new ProblemDocument(
                type: 'urn:question-answer:problem:invalid-cursor',
                title: 'Bad Request',
                status: 400,
                detail: 'The supplied pagination cursor is invalid.',
                instance: $instance,
            ),
        );
    }
}
