<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

use QuestionAnswer\Contracts\Http\Request;
use QuestionAnswer\Contracts\Http\Response;

/**
 * The pre-boot page cache: answers anonymous GET and HEAD hits without the kernel or the database.
 *
 * It depends on nothing but a filesystem store and the HTTP contracts — no container, no router,
 * no connection — which is what makes "zero queries on a hit" structural rather than a promise: a
 * hit path has no connection to query.
 *
 * Only a fixed allowlist of response headers is stored. Storing everything a handler produced would
 * put `Set-Cookie`, `Authorization` echoes and per-request ids into a shared file; the policy
 * already refuses `Set-Cookie`, but the allowlist means a future handler cannot leak one by
 * accident.
 *
 * `store()` refuses anything the policy rejects and returns false, so a caller that mislabels a
 * response fails closed.
 */
final class L1PageCache
{
    /**
     * Headers worth replaying; everything else is either regenerated or per-request.
     *
     * @var list<string>
     */
    public const STORED_HEADERS = ['content-type', 'content-language', 'cache-control', 'vary', 'etag', 'last-modified'];

    public function __construct(
        private readonly AtomicFileCache $cache,
        private readonly PageCachePolicy $policy,
    ) {
    }

    /**
     * @return Response|null Null when the request may not be served from cache or the entry is absent.
     */
    public function serve(
        Request $request,
        string $locale,
        string $representation = 'html',
        string $theme = 'default',
        bool $pendingMfa = false,
    ): ?Response {
        if ($this->policy->mayServe($request, $pendingMfa) !== null) {
            return null;
        }

        $key = PageCacheKey::build($request->path, $this->queryOf($request), $locale, $representation, $theme);

        $entry = $this->cache->get($key);

        if (!is_array($entry) || !is_int($entry['status'] ?? null) || !is_string($entry['body'] ?? null)) {
            return null;
        }

        /** @var array<string, string> $headers */
        $headers = is_array($entry['headers'] ?? null) ? $entry['headers'] : [];

        return new Response(
            $entry['status'],
            strtoupper($request->method) === 'HEAD' ? '' : $entry['body'],
            $headers,
        );
    }

    public function store(
        Request $request,
        Response $response,
        string $locale,
        int $ttlSeconds,
        string $representation = 'html',
        string $theme = 'default',
        bool $pendingMfa = false,
    ): bool {
        if (!$this->policy->isStorable($request, $response, $pendingMfa)) {
            return false;
        }

        $key = PageCacheKey::build($request->path, $this->queryOf($request), $locale, $representation, $theme);

        return $this->cache->setWithTags(
            $key,
            [
                'status' => $response->status,
                'body' => $response->body,
                'headers' => $this->storableHeaders($response),
            ],
            $ttlSeconds,
            ['page'],
        );
    }

    /**
     * @return array<string, string>
     */
    private function storableHeaders(Response $response): array
    {
        $stored = [];

        foreach ($response->headers as $name => $value) {
            if (!is_string($value)) {
                continue;
            }

            if (in_array(strtolower($name), self::STORED_HEADERS, true)) {
                $stored[$name] = $value;
            }
        }

        return $stored;
    }

    /**
     * @return array<string, string>
     */
    private function queryOf(Request $request): array
    {
        $query = [];

        foreach ($request->query as $name => $value) {
            if (is_string($value)) {
                $query[$name] = $value;
            }
        }

        return $query;
    }
}
