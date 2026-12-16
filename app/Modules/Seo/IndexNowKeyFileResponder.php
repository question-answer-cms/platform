<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use QuestionAnswer\Contracts\Http\Response;

/**
 * Serves the IndexNow verification key file from the site root (`/{key}.txt`, SEO-008).
 */
final class IndexNowKeyFileResponder
{
    public function __construct(
        private readonly IndexNowConfig $config,
    ) {
    }

    public function respond(string $requestPath): Response
    {
        if (!$this->config->enabled || !hash_equals($this->config->keyFilePath(), $requestPath)) {
            return new Response(
                status: 404,
                body: 'Not Found',
                headers: [
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'no-store',
                ],
            );
        }

        return new Response(
            status: 200,
            body: $this->config->key,
            headers: [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'public, max-age=3600',
            ],
        );
    }
}
