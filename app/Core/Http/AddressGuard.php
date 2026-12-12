<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

/**
 * The address allow-list for egress: which IPs an outbound connection may reach.
 *
 * It is a **deny-list expressed as ranges**, because the set of addresses that must never be reached
 * is short and known, while the set of public addresses is unbounded. The ranges cover everything an
 * SSRF attack wants: loopback, RFC 1918 private, link-local (including the cloud metadata address),
 * CGNAT, multicast, unspecified, and the IPv4 addresses embedded in IPv6 — which is the form that
 * slips past naive checks.
 *
 * **Every check happens on the resolved address, at dial time.** A hostname is not an address; a
 * check on the hostname is a check on a string the attacker chose. The client resolves once and hands
 * the *address* it validated to the transport, so a second DNS lookup cannot redirect the connection.
 *
 * Exposed as a public class so a non-HTTP client — SMTP to a configured relay, for instance — can
 * apply the same rule.
 */
final class AddressGuard
{
    /**
     * IPv4 ranges that are never permitted, as [network, prefix length].
     *
     * @var list<array{string, int}>
     */
    private const IPV4_BLOCKED = [
        ['0.0.0.0', 8],          // "this network"
        ['10.0.0.0', 8],         // RFC 1918
        ['100.64.0.0', 10],      // CGNAT
        ['127.0.0.0', 8],        // loopback
        ['169.254.0.0', 16],     // link-local, including 169.254.169.254 metadata
        ['172.16.0.0', 12],      // RFC 1918
        ['192.0.0.0', 24],       // IETF protocol assignments
        ['192.0.2.0', 24],       // TEST-NET-1
        ['192.88.99.0', 24],     // 6to4 relay anycast
        ['192.168.0.0', 16],     // RFC 1918
        ['198.18.0.0', 15],      // benchmarking
        ['198.51.100.0', 24],    // TEST-NET-2
        ['203.0.113.0', 24],     // TEST-NET-3
        ['224.0.0.0', 4],        // multicast
        ['240.0.0.0', 4],        // reserved, including broadcast
    ];

    /**
     * IPv6 ranges that are never permitted, as [network, prefix length].
     *
     * @var list<array{string, int}>
     */
    private const IPV6_BLOCKED = [
        ['::', 128],             // unspecified
        ['::1', 128],            // loopback
        ['100::', 64],           // discard-only
        ['2001:db8::', 32],      // documentation
        ['fc00::', 7],           // unique local
        ['fe80::', 10],          // link-local
        ['ff00::', 8],           // multicast
    ];

    public function isPublic(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            // Not an IP at all: refuse rather than guess what the caller meant.
            return false;
        }

        if (strlen($packed) === 4) {
            return !$this->inAnyRange($packed, self::IPV4_BLOCKED);
        }

        // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::/96) carry an IPv4 address that must be
        // checked as IPv4; otherwise "::ffff:169.254.169.254" would pass as "some IPv6 address".
        foreach (['::ffff:', '64:ff9b::'] as $prefix) {
            $prefixPacked = inet_pton($prefix . '0.0.0.0');
            $prefixLength = 96;

            if ($prefixPacked !== false && $this->inRange($packed, $prefixPacked, $prefixLength)) {
                $embedded = substr($packed, 12, 4);

                return !$this->inAnyRange($embedded, self::IPV4_BLOCKED);
            }
        }

        return !$this->inAnyRange($packed, self::IPV6_BLOCKED);
    }

    /**
     * @throws UnsafeDestination When the address is not allowed.
     */
    public function assertPublic(string $address, string $host = ''): void
    {
        if ($this->isPublic($address)) {
            return;
        }

        throw UnsafeDestination::forAddress($host === '' ? $address : $host);
    }

    /**
     * @param list<array{string, int}> $ranges
     */
    private function inAnyRange(string $packed, array $ranges): bool
    {
        foreach ($ranges as [$network, $prefixLength]) {
            $networkPacked = inet_pton($network);

            if ($networkPacked !== false && $this->inRange($packed, $networkPacked, $prefixLength)) {
                return true;
            }
        }

        return false;
    }

    private function inRange(string $packed, string $networkPacked, int $prefixLength): bool
    {
        if (strlen($packed) !== strlen($networkPacked)) {
            return false;
        }

        $wholeBytes = intdiv($prefixLength, 8);
        $remainingBits = $prefixLength % 8;

        if ($wholeBytes > 0 && substr($packed, 0, $wholeBytes) !== substr($networkPacked, 0, $wholeBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packed[$wholeBytes]) & $mask) === (ord($networkPacked[$wholeBytes]) & $mask);
    }
}
