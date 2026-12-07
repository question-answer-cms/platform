<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Request;

/**
 * Builds the immutable Request from PHP's globals, under limits and a host allow-list.
 *
 * The two security decisions here are worth stating because both differ from what a
 * naive adapter does:
 *
 * 1. **The Host header is validated, not trusted.** A Host header is attacker-controlled
 *    on every request, and it decides absolute URL generation, password-reset links and
 *    cookie scope. A host outside the configured list is refused with 400 rather than
 *    used to build a URL.
 * 2. **`X-Forwarded-For` is ignored.** The client IP is `REMOTE_ADDR` only. Honouring a
 *    forwarding header without a trusted proxy list lets anyone spoof their address past
 *    rate limiting and audit logging.
 */
final class RequestFactory
{
    /**
     * @param list<string> $trustedHosts Lowercased hostnames without a port, for example "example.com".
     */
    public function __construct(
        private readonly array $trustedHosts,
        private readonly RequestLimits $limits = new RequestLimits(),
    ) {
        if ($this->trustedHosts === []) {
            throw new InvalidArgumentException(
                'At least one trusted host must be configured; an empty list would accept any Host header.'
            );
        }
    }

    /**
     * Build a request from the live superglobals. This is the only method that reads them.
     */
    public function fromGlobals(): Request
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        /** @var array<string, mixed> $query */
        $query = $_GET;

        // Refuse a declared oversize before reading anything. CONTENT_LENGTH is the
        // client's claim, so it never replaces the real check in build(), but it costs
        // one comparison and stops the common oversized POST from being buffered at all.
        $declared = $server['CONTENT_LENGTH'] ?? null;

        if (is_numeric($declared) && (int) $declared > $this->limits->maxBodyBytes) {
            throw new HttpRequestRejected(413, 'The request body is too large.');
        }

        // Read at most one byte past the ceiling, so the buffer is bounded while build()
        // can still tell "exactly at the limit" from "over it". An unbounded read would
        // exhaust memory on a small shared host before the size check ever ran.
        /** @var int<0, max> $readBytes */
        $readBytes = $this->limits->maxBodyBytes + 1;

        $body = file_get_contents(
            'php://input',
            false,
            null,
            0,
            $readBytes
        );

        return $this->build($server, $query, is_string($body) ? $body : '');
    }

    /**
     * @param array<string, mixed> $server Globals-shaped server array.
     * @param array<string, mixed> $query  Parsed query parameters.
     *
     * @throws HttpRequestRejected When the request exceeds a limit or fails host validation.
     */
    public function build(array $server, array $query, string $rawBody): Request
    {
        $headers = $this->headers($server);

        if (count($headers) > $this->limits->maxHeaders) {
            throw new HttpRequestRejected(431, 'Too many header fields.');
        }

        $requestUri = $this->string($server, 'REQUEST_URI', '/');

        if (strlen($requestUri) > $this->limits->maxUriLength) {
            throw new HttpRequestRejected(414, 'The request URI is too long.');
        }

        if (strlen($rawBody) > $this->limits->maxBodyBytes) {
            throw new HttpRequestRejected(413, 'The request body is too large.');
        }

        $path = $this->path($requestUri);
        $host = $this->host($server);
        $method = strtoupper($this->string($server, 'REQUEST_METHOD', 'GET'));

        return new Request(
            method: $method,
            path: $path,
            query: $query,
            headers: $headers,
            cookies: $this->cookies($this->string($server, 'HTTP_COOKIE', '')),
            body: $rawBody,
            scheme: $this->scheme($server),
            host: $host,
            clientIp: $this->string($server, 'REMOTE_ADDR', '127.0.0.1'),
        );
    }

    /**
     * @param array<string, mixed> $server
     *
     * @return array<string, string>
     */
    private function headers(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $name = match (true) {
                str_starts_with($key, 'HTTP_') => substr($key, 5),
                $key === 'CONTENT_TYPE' => 'CONTENT_TYPE',
                $key === 'CONTENT_LENGTH' => 'CONTENT_LENGTH',
                default => null,
            };

            if ($name === null) {
                continue;
            }

            $headers[strtolower(str_replace('_', '-', $name))] = (string) $value;
        }

        return $headers;
    }

    /**
     * Strip the query string, require a root-relative path, and refuse control bytes.
     */
    private function path(string $requestUri): string
    {
        $path = strtok($requestUri, '?');

        if ($path === false) {
            $path = '/';
        }

        if ($path[0] !== '/') {
            throw new HttpRequestRejected(400, 'The request path must be root-relative.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new HttpRequestRejected(400, 'The request path contains control characters.');
        }

        return $path;
    }

    /**
     * Validate the Host header against the configured list.
     *
     * @param array<string, mixed> $server
     */
    private function host(array $server): string
    {
        $raw = $this->string($server, 'HTTP_HOST', '');

        if ($raw === '') {
            throw new HttpRequestRejected(400, 'The request has no Host header.');
        }

        if (preg_match('/[\x00-\x20\x7f]/', $raw) === 1) {
            throw new HttpRequestRejected(400, 'The Host header contains disallowed characters.');
        }

        $normalized = $this->normalizeHost($raw);

        foreach ($this->trustedHosts as $trusted) {
            if ($normalized === $this->normalizeHost($trusted)) {
                return $normalized;
            }
        }

        throw new HttpRequestRejected(400, 'The Host header is not one of the configured hosts.');
    }

    /**
     * Parse a Host header strictly, rejecting anything that is not a bare host plus an
     * optional valid port.
     *
     * Stripping "everything after the last colon" is the bug this replaces: it turns
     * `example.com:80@evil.com` into `example.com`, and `example.com...` into a trusted
     * host. A Host header is attacker-controlled, so it is parsed rather than trimmed —
     * any character that is not part of a hostname or a valid port is a rejection.
     */
    private function normalizeHost(string $raw): string
    {
        $host = strtolower(trim($raw));

        if ($host === '') {
            throw new HttpRequestRejected(400, 'The Host header is empty.');
        }

        // Userinfo can never appear in a Host header; "@" is the giveaway for
        // "example.com:80@evil.com" where the real destination is evil.com.
        if (str_contains($host, '@')) {
            throw new HttpRequestRejected(400, 'The Host header contains userinfo.');
        }

        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');

            if ($end === false) {
                throw new HttpRequestRejected(400, 'The Host header has an unterminated IPv6 literal.');
            }

            $address = substr($host, 0, $end + 1);
            $rest = substr($host, $end + 1);

            if ($rest !== '') {
                if (preg_match('/^:(\d{1,5})$/', $rest, $matches) !== 1) {
                    throw new HttpRequestRejected(400, 'The Host header has an invalid port.');
                }

                $this->assertPortRange((int) $matches[1]);
            }

            return $address;
        }

        if (substr_count($host, ':') > 1) {
            throw new HttpRequestRejected(400, 'The Host header has more than one port separator.');
        }

        if (($colon = strpos($host, ':')) !== false) {
            $port = substr($host, $colon + 1);
            $host = substr($host, 0, $colon);

            if (preg_match('/^\d{1,5}$/', $port) !== 1) {
                throw new HttpRequestRejected(400, 'The Host header has an invalid port.');
            }

            $this->assertPortRange((int) $port);
        }

        // A fully-qualified name may end in exactly one dot; a second one is malformed.
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if ($host === '') {
            throw new HttpRequestRejected(400, 'The Host header is empty.');
        }

        if (preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host) !== 1) {
            throw new HttpRequestRejected(400, 'The Host header contains disallowed characters.');
        }

        return $host;
    }

    private function assertPortRange(int $port): void
    {
        if ($port < 1 || $port > 65535) {
            throw new HttpRequestRejected(400, 'The Host header has an out-of-range port.');
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    private function scheme(array $server): string
    {
        $https = $this->string($server, 'HTTPS', '');

        return $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http';
    }

    /**
     * @return array<string, string>
     */
    private function cookies(string $header): array
    {
        $cookies = [];

        foreach (explode(';', $header) as $pair) {
            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);
            $name = trim($name);

            if ($name !== '') {
                $cookies[$name] = urldecode(trim($value));
            }
        }

        return $cookies;
    }

    /**
     * @param array<string, mixed> $server
     */
    private function string(array $server, string $key, string $default): string
    {
        $value = $server[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }
}
