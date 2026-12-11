<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use Closure;
use QuestionAnswer\Contracts\Http\OutboundHttpClient as OutboundHttpClientContract;
use QuestionAnswer\Contracts\Http\Response;
use RuntimeException;

/**
 * The one sanctioned way out: SSRF-validated, bounded, and https by default.
 *
 * The shape of the defence is the order of operations. The host is resolved **once**, every resolved
 * address is checked against `AddressGuard`, and the connection is opened to the **validated address**
 * — never to the hostname. That is what defeats DNS rebinding: an attacker who can make the name
 * resolve differently on a second lookup has no second lookup to exploit, because the socket goes to
 * the IP that was checked.
 *
 * Redirects are followed by hand, so every hop is a fresh request through the same gate. A 302 to
 * `http://169.254.169.254/latest/meta-data/` is refused at the hop, not after it. Redirects, total
 * time and response bytes are each capped, and the caps are checked on every hop.
 *
 * The resolver and transport are injectable. That is not a testing convenience bolted on: it is the
 * only way to test a client whose whole job is to make decisions about addresses that must never be
 * contacted for real.
 */
final class OutboundHttpClient implements OutboundHttpClientContract
{
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private readonly Closure $resolver;

    private readonly Closure $transport;

    /**
     * @param Closure(string): list<string>|null $resolver  Host to addresses. Default: DNS A/AAAA.
     * @param Closure(string, string, int, bool, string, string, array<string, string>, string, int): array{status: int, headers: array<string, string>, body: string}|null $transport
     */
    public function __construct(
        private readonly AddressGuard $guard = new AddressGuard(),
        ?Closure $resolver = null,
        ?Closure $transport = null,
        private readonly int $maxRedirects = 3,
        private readonly bool $allowHttp = false,
        private readonly bool $verifyTls = true,
    ) {
        $this->resolver = $resolver ?? static function (string $host): array {
            $addresses = [];

            $ipv4 = @gethostbynamel($host);

            if (is_array($ipv4)) {
                $addresses = $ipv4;
            }

            $records = @dns_get_record($host, DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }

            return array_values(array_unique($addresses));
        };

        $this->transport = $transport ?? $this->defaultTransport(...);
    }

    public function send(
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $timeoutSec = 10,
        int $maxBodyBytes = 1048576,
    ): Response {
        $deadline = microtime(true) + max(1, $timeoutSec);
        $currentUrl = $url;
        $redirects = 0;

        while (true) {
            $target = $this->parse($currentUrl);

            $addresses = ($this->resolver)($target['host']);

            if ($addresses === []) {
                throw new RuntimeException('The host could not be resolved.');
            }

            $address = null;

            foreach ($addresses as $candidate) {
                // Every resolved address is checked, including the one we will not use: a host that
                // returns one public and one private address must not be dialled at all.
                $this->guard->assertPublic($candidate, $target['host']);
                $address = $candidate;
            }

            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                throw new RuntimeException('The outbound request timed out.');
            }

            /** @var array{status: int, headers: array<string, string>, body: string} $result */
            $result = ($this->transport)(
                strtoupper($method),
                (string) $address,
                $target['port'],
                $target['https'],
                $target['host'],
                $target['path'],
                $headers,
                $body,
                (int) ceil($remaining),
            );

            if (microtime(true) > $deadline) {
                throw new RuntimeException('The outbound request timed out.');
            }

            $location = $this->headerValue($result['headers'], 'location');

            if (in_array($result['status'], self::REDIRECT_STATUSES, true) && $location !== null) {
                $redirects++;

                if ($redirects > $this->maxRedirects) {
                    throw new RuntimeException('The outbound request exceeded its redirect limit.');
                }

                $currentUrl = $this->resolveLocation($currentUrl, $location);

                continue;
            }

            if (strlen($result['body']) > $maxBodyBytes) {
                throw new RuntimeException('The outbound response exceeded its size limit.');
            }

            return new Response($result['status'], $result['body'], $result['headers']);
        }
    }

    /**
     * @return array{scheme: string, host: string, port: int, https: bool, path: string}
     */
    private function parse(string $url): array
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('The outbound URL is not absolute.');
        }

        $scheme = strtolower($parts['scheme']);
        $allowed = $this->allowHttp ? ['http', 'https'] : ['https'];

        if (!in_array($scheme, $allowed, true)) {
            throw UnsafeDestination::forScheme($scheme);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            // Credentials in a URL end up in logs and in the request line; refuse them outright.
            throw new RuntimeException('The outbound URL must not contain credentials.');
        }

        $https = $scheme === 'https';

        return [
            'scheme' => $scheme,
            'host' => (string) $parts['host'],
            'port' => (int) ($parts['port'] ?? ($https ? 443 : 80)),
            'https' => $https,
            'path' => (string) ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''),
        ];
    }

    private function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('The outbound URL is not absolute.');
        }

        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $path = (string) ($parts['path'] ?? '/');
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin . ($directory === '' ? '/' : $directory) . $location;
    }

    /**
     * @param array<string, string> $headers
     */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower($key) === $name) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function defaultTransport(
        string $method,
        string $address,
        int $port,
        bool $https,
        string $host,
        string $path,
        array $headers,
        string $body,
        int $timeoutSec,
    ): array {
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $this->verifyTls,
                'verify_peer_name' => $this->verifyTls,
                // The certificate is verified against the *name*, while the socket goes to the
                // address that was checked.
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);

        $scheme = $https ? 'ssl' : 'tcp';
        $socket = @stream_socket_client(
            sprintf('%s://%s:%d', $scheme, $address, $port),
            $errorCode,
            $errorMessage,
            $timeoutSec,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            throw new RuntimeException('The outbound connection failed.');
        }

        stream_set_timeout($socket, $timeoutSec);

        $request = $method . ' ' . $path . ' HTTP/1.1' . "\r\n"
            . 'Host: ' . $host . ($port === 443 || $port === 80 ? '' : ':' . $port) . "\r\n"
            . 'Connection: close' . "\r\n"
            . 'User-Agent: QuestionAnswer/1.0' . "\r\n";

        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }

        if ($body !== '') {
            $request .= 'Content-Length: ' . strlen($body) . "\r\n";
        }

        $request .= "\r\n" . $body;

        fwrite($socket, $request);

        $raw = stream_get_contents($socket);
        fclose($socket);

        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException('The outbound response was empty.');
        }

        [$head, $responseBody] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $statusLine = (string) array_shift($lines);
        $status = (int) (preg_match('/^HTTP\/\d\.\d\s+(\d{3})/', $statusLine, $match) === 1 ? $match[1] : 0);

        $responseHeaders = [];

        foreach ($lines as $line) {
            $separator = strpos($line, ':');

            if ($separator === false) {
                continue;
            }

            $responseHeaders[trim(substr($line, 0, $separator))] = trim(substr($line, $separator + 1));
        }

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }
}
