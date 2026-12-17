<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Api;

use QuestionAnswer\Contracts\Http\Response;

/**
 * RFC 9457 Problem Details response builder for /api/v1 error responses (API-002).
 */
final readonly class ProblemDocument
{
    /**
     * @param array<string, mixed> $extensions
     */
    public function __construct(
        public string $type,
        public string $title,
        public int $status,
        public string $detail,
        public ?string $instance = null,
        public array $extensions = [],
    ) {
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public function toResponse(array $extraHeaders = []): Response
    {
        $payload = [
            'type' => $this->type,
            'title' => $this->title,
            'status' => $this->status,
            'detail' => $this->detail,
        ];

        if ($this->instance !== null && $this->instance !== '') {
            $payload['instance'] = $this->instance;
        }

        foreach ($this->extensions as $key => $value) {
            if (!array_key_exists($key, $payload)) {
                $payload[$key] = $value;
            }
        }

        $headers = array_merge(
            [
                'Content-Type' => 'application/problem+json; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
            $extraHeaders,
        );

        return new Response(
            status: $this->status,
            body: json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            headers: $headers,
        );
    }
}
