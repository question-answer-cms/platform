<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

/**
 * The cache headers for public and private responses.
 *
 * **Public** responses get a strong `ETag` derived from the body, a `Last-Modified`, and
 * `Cache-Control: public, max-age=…`. A strong validator is deliberate: the bytes are what they are,
 * and a weak ETag would let a proxy serve a byte-different body it considers equivalent.
 *
 * **Private** responses get `Cache-Control: private, no-store` and `Vary: Cookie`. `no-store` rather
 * than `no-cache` because these responses may contain personal data, and `no-cache` still permits a
 * copy to be written to disk by an intermediary. `Vary: Cookie` is belt and braces for the proxies
 * that ignore `private`.
 *
 * The `Vary` header also names `Accept-Encoding` on public responses: this layer stores uncompressed
 * bodies, and a shared cache that ignores encoding could hand gzip bytes to a client that asked for
 * identity.
 */
final class HttpCacheHeaders
{
    public const PUBLIC_VARY = 'Accept-Encoding';

    public const PRIVATE_VARY = 'Cookie';

    /**
     * @return array<string, string>
     */
    public function forPublic(string $body, ?int $lastModified, int $maxAgeSeconds): array
    {
        $headers = [
            'ETag' => $this->etagFor($body),
            'Cache-Control' => 'public, max-age=' . max(0, $maxAgeSeconds),
            'Vary' => self::PUBLIC_VARY,
        ];

        if ($lastModified !== null) {
            $headers['Last-Modified'] = $this->httpDate($lastModified);
        }

        return $headers;
    }

    /**
     * @param bool $noStore False only when the caller has a reason to allow a private cache to keep it.
     *
     * @return array<string, string>
     */
    public function forPrivate(bool $noStore = true): array
    {
        return [
            'Cache-Control' => $noStore ? 'private, no-store, max-age=0' : 'private, max-age=0',
            'Vary' => self::PRIVATE_VARY,
        ];
    }

    public function etagFor(string $body): string
    {
        return '"' . hash('sha256', $body) . '"';
    }

    public function httpDate(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';
    }
}
