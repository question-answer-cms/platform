<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Http\Response;

/**
 * Deterministic JSON and RFC 9457 problem response builder for /api/v1 (API-001).
 */
final class ApiV1JsonResponder
{
    /**
     * @param array<string, mixed> $payload
     */
    public function json(array $payload, int $status = 200): Response
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new Response(
            status: $status,
            body: $body,
            headers: [
                'Content-Type' => 'application/json; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function problem(int $status, string $title, string $detail, string $type = 'about:blank'): Response
    {
        $body = json_encode(
            [
                'type' => $type,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return new Response(
            status: $status,
            body: $body,
            headers: [
                'Content-Type' => 'application/problem+json; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
