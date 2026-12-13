<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use InvalidArgumentException;

/**
 * A COSE public key, converted to the PEM OpenSSL wants and verified in one place.
 *
 * The three algorithms WebAuthn authenticators actually ship are supported and everything else is
 * refused: **ES256** (`-7`), **EdDSA** (`-8`, Ed25519) and **RS256** (`-257`). Accepting an algorithm
 * the server does not understand would be a path to a signature nobody checks.
 *
 * The key is read from the COSE map, never from a caller-supplied algorithm field, so an attacker
 * cannot declare one algorithm and sign with another.
 */
final class CoseKey
{
    public const ES256 = -7;

    public const EDDSA = -8;

    public const RS256 = -257;

    private const SUPPORTED = [self::ES256, self::EDDSA, self::RS256];

    private function __construct(
        public readonly int $algorithm,
        private readonly string $pem,
    ) {
    }

    /**
     * @throws InvalidArgumentException When the key is malformed or uses an unsupported algorithm.
     */
    public static function fromCose(string $bytes): self
    {
        $map = CborDecoder::decode($bytes);

        if (!is_array($map)) {
            throw new InvalidArgumentException('A COSE key must be a map.');
        }

        $kty = $map[1] ?? null;
        $alg = $map[3] ?? null;

        if (!is_int($alg) || !in_array($alg, self::SUPPORTED, true)) {
            throw new InvalidArgumentException('Unsupported COSE algorithm.');
        }

        $pem = match ($alg) {
            self::ES256 => self::ec2Pem($map, $kty),
            self::EDDSA => self::okpPem($map, $kty),
            self::RS256 => self::rsaPem($map, $kty),
        };

        return new self($alg, $pem);
    }

    public function verify(string $data, string $signature): bool
    {
        if ($signature === '') {
            return false;
        }

        $algorithm = $this->algorithm === self::EDDSA ? 0 : OPENSSL_ALGO_SHA256;

        return openssl_verify($data, $signature, $this->pem, $algorithm) === 1;
    }

    /**
     * @param array<int|string, mixed> $map
     */
    private static function ec2Pem(array $map, mixed $kty): string
    {
        if ($kty !== 2 || ($map[-1] ?? null) !== 1) {
            throw new InvalidArgumentException('ES256 requires an EC2 P-256 key.');
        }

        $x = $map[-2] ?? null;
        $y = $map[-3] ?? null;

        if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new InvalidArgumentException('The EC2 point is not 32-byte coordinates.');
        }

        // SubjectPublicKeyInfo { AlgorithmIdentifier { ecPublicKey, prime256v1 }, BIT STRING point }
        $algorithm = self::sequence(self::oid('1.2.840.10045.2.1') . self::oid('1.2.840.10045.3.1.7'));
        $point = "\x04" . $x . $y;

        return self::pem(self::sequence($algorithm . self::bitString($point)));
    }

    /**
     * @param array<int|string, mixed> $map
     */
    private static function okpPem(array $map, mixed $kty): string
    {
        if ($kty !== 1 || ($map[-1] ?? null) !== 6) {
            throw new InvalidArgumentException('EdDSA requires an OKP Ed25519 key.');
        }

        $x = $map[-2] ?? null;

        if (!is_string($x) || strlen($x) !== 32) {
            throw new InvalidArgumentException('The Ed25519 key is not 32 bytes.');
        }

        $algorithm = self::sequence(self::oid('1.3.101.112'));

        return self::pem(self::sequence($algorithm . self::bitString($x)));
    }

    /**
     * @param array<int|string, mixed> $map
     */
    private static function rsaPem(array $map, mixed $kty): string
    {
        if ($kty !== 3) {
            throw new InvalidArgumentException('RS256 requires an RSA key.');
        }

        $n = $map[-1] ?? null;
        $e = $map[-2] ?? null;

        if (!is_string($n) || !is_string($e) || $n === '' || $e === '') {
            throw new InvalidArgumentException('The RSA key is missing its modulus or exponent.');
        }

        $publicKey = self::sequence(self::integer($n) . self::integer($e));
        $algorithm = self::sequence(self::oid('1.2.840.113549.1.1.1') . "\x05\x00");

        return self::pem(self::sequence($algorithm . self::bitString($publicKey)));
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function sequence(string $content): string
    {
        return "\x30" . self::length(strlen($content)) . $content;
    }

    private static function bitString(string $content): string
    {
        return "\x03" . self::length(strlen($content) + 1) . "\x00" . $content;
    }

    private static function integer(string $value): string
    {
        while (strlen($value) > 1 && $value[0] === "\x00" && (ord($value[1]) & 0x80) === 0) {
            $value = substr($value, 1);
        }

        // A positive integer whose top bit is set needs a leading zero.
        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }

        return "\x02" . self::length(strlen($value)) . $value;
    }

    private static function oid(string $dotted): string
    {
        $parts = array_map('intval', explode('.', $dotted));
        $body = chr(($parts[0] * 40 + $parts[1]) & 0xFF);

        foreach (array_slice($parts, 2) as $part) {
            if ($part < 128) {
                $body .= chr($part & 0xFF);

                continue;
            }

            // Base-128, most significant group first; the continuation bit belongs on every group
            // except the last one.
            $groups = [];

            while ($part > 0) {
                $groups[] = $part & 0x7F;
                $part >>= 7;
            }

            $groups = array_reverse($groups);
            $last = count($groups) - 1;

            foreach ($groups as $index => $group) {
                $body .= chr(($index === $last ? $group : $group | 0x80) & 0xFF);
            }
        }

        return "\x06" . self::length(strlen($body)) . $body;
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length & 0xFF);
        }

        $encoded = '';

        while ($length > 0) {
            $encoded = chr($length & 0xFF) . $encoded;
            $length >>= 8;
        }

        return chr((0x80 | strlen($encoded)) & 0xFF) . $encoded;
    }
}
