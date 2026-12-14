<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use QuestionAnswer\Contracts\Security\SecretBox;
use RuntimeException;

/**
 * Optional DKIM signing (RFC 6376 RSA-SHA256, RFC 8463 Ed25519-SHA256).
 *
 * The private key is an **encrypted envelope**, never a PEM string in configuration: configuration ends
 * up in backups, tickets and repository history, and a DKIM key in any of those lets anyone sign mail
 * as the domain. The envelope is bound to `dkim:<selector>:<domain>` as associated data, so a key
 * copied into another domain's configuration cannot be opened.
 *
 * Signing is deliberately separate from building the message: the transport hands in the final header
 * lines and body, the signer returns the `DKIM-Signature` header, and the transport writes it. That is
 * the only way the signature covers exactly the bytes that go on the wire.
 */
final class DkimSigner
{
    public const RSA = 'rsa-sha256';

    public const EDDSA = 'ed25519-sha256';

    /**
     * @param string $privateKeyEnvelope SecretBox ciphertext of the PEM private key.
     */
    public function __construct(
        private readonly SecretBox $box,
        private readonly string $domain,
        private readonly string $selector,
        private readonly string $privateKeyEnvelope,
        private readonly string $algorithm = self::RSA,
    ) {
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $domain) !== 1) {
            throw new RuntimeException('The DKIM domain is not a valid domain name.');
        }

        if (preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9_-]*[a-zA-Z0-9])?$/', $selector) !== 1) {
            throw new RuntimeException('The DKIM selector is not valid.');
        }

        if (!in_array($algorithm, [self::RSA, self::EDDSA], true)) {
            throw new RuntimeException('Unsupported DKIM algorithm: ' . $algorithm);
        }
    }

    /**
     * Sign a message body and its header lines, returning the complete DKIM-Signature header line
     * without the trailing CRLF.
     *
     * @param list<string> $headerLines Header lines as they will be written, without CRLF.
     */
    public function sign(array $headerLines, string $body): string
    {
        $signedHeaders = ['From', 'To', 'Subject', 'Date', 'Message-ID'];

        $bodyHash = base64_encode(hash('sha256', $this->canonicalBody($body), true));

        $headerNames = [];

        foreach ($signedHeaders as $name) {
            $line = $this->findHeader($headerLines, $name);

            if ($line !== null) {
                $headerNames[] = $name;
            }
        }

        $dkimValue = 'v=1; a=' . $this->algorithm
            . '; c=relaxed/simple; d=' . $this->domain
            . '; s=' . $this->selector
            . '; t=' . time()
            . '; bh=' . $bodyHash
            . '; h=' . implode(':', $headerNames)
            . '; b=';

        $data = '';

        foreach ($headerNames as $name) {
            $line = $this->findHeader($headerLines, $name);

            if ($line !== null) {
                $data .= $this->canonicalHeader($line) . "\r\n";
            }
        }

        $data .= $this->canonicalHeader('DKIM-Signature: ' . $dkimValue) . "\r\n";

        return 'DKIM-Signature: ' . $dkimValue . $this->signature($data);
    }

    /**
     * The DNS TXT record to publish at `<selector>._domainkey.<domain>`.
     */
    public function dnsRecord(): string
    {
        $details = openssl_pkey_get_details($this->privateKey());

        if ($details === false || !isset($details['key']) || !is_string($details['key'])) {
            throw new RuntimeException('The DKIM private key could not be read.');
        }

        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $details['key']), true);

        if (!is_string($der)) {
            throw new RuntimeException('The DKIM public key could not be encoded.');
        }

        $keyType = $this->algorithm === self::EDDSA ? 'ed25519' : 'rsa';

        return 'v=DKIM1; k=' . $keyType . '; p=' . base64_encode($der);
    }

    public function domain(): string
    {
        return $this->domain;
    }

    public function selector(): string
    {
        return $this->selector;
    }

    private function signature(string $data): string
    {
        $key = $this->privateKey();

        if ($this->algorithm === self::EDDSA) {
            $seedKeypair = 'sodium_crypto_sign_seed_keypair';
            $secretKey = 'sodium_crypto_sign_secretkey';
            $detached = 'sodium_crypto_sign_detached';

            if (!function_exists($seedKeypair) || !function_exists($secretKey) || !function_exists($detached)) {
                throw new RuntimeException('Ed25519 DKIM signing requires the sodium extension.');
            }

            if (!is_string($key) || strlen($key) < 32) {
                throw new RuntimeException('The Ed25519 key is not a 32-byte seed.');
            }

            $pair = $seedKeypair(substr($key, 0, 32));

            $signature = $detached(hash('sha256', $data, true), $secretKey($pair));

            return base64_encode((string) $signature);
        }

        if (openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256) !== true) {
            throw new RuntimeException('The message could not be signed.');
        }

        return base64_encode($signature);
    }

    private function privateKey(): mixed
    {
        $pem = $this->box->decrypt($this->privateKeyEnvelope, 'dkim:' . $this->selector . ':' . $this->domain);

        $key = openssl_pkey_get_private($pem);

        if ($key === false) {
            throw new RuntimeException('The DKIM private key could not be parsed.');
        }

        return $key;
    }

    /**
     * Simple body canonicalization: strip trailing empty lines, keep one CRLF.
     */
    private function canonicalBody(string $body): string
    {
        $normalised = str_replace(["\r\n", "\r"], "\n", $body);
        $trimmed = rtrim($normalised, "\n");

        if ($trimmed === '') {
            return "\r\n";
        }

        return str_replace("\n", "\r\n", $trimmed) . "\r\n";
    }

    /**
     * Relaxed header canonicalization: lowercase the name, unfold, collapse whitespace, trim.
     */
    private function canonicalHeader(string $line): string
    {
        $position = strpos($line, ':');

        if ($position === false) {
            return trim($line);
        }

        $name = strtolower(substr($line, 0, $position));
        $value = substr($line, $position + 1);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return $name . ':' . trim($value);
    }

    /**
     * @param list<string> $lines
     */
    private function findHeader(array $lines, string $name): ?string
    {
        foreach ($lines as $line) {
            if (stripos($line, $name . ':') === 0) {
                return $line;
            }
        }

        return null;
    }
}
