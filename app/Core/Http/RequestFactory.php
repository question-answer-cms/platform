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

        $body = @file_get_contents('php://input');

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
     * Lowercase, drop the port and a trailing dot, so "Example.com:8443." matches "example.com".
     */
    private function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));

        if (str_starts_with($host, '[')) {
            // IPv6 literal: keep the address, drop the port.
            $end = strpos($host, ']');
            $host = $end === false ? $host : substr($host, 0, $end + 1);
        } elseif (($colon = strrpos($host, ':')) !== false) {
            $host = substr($host, 0, $colon);
        }

        return rtrim($host, '.');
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
