<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Security;

use RuntimeException;

/**
 * Builds the byte strings a browser would send for a WebAuthn ceremony.
 *
 * A real authenticator is not available in a unit test, so the fixture plays its part: it holds a
 * generated key, produces the COSE key, the authenticator data, clientDataJSON and a genuine signature.
 * Verification is then exercised against real cryptography rather than a mock of it.
 */
final class WebAuthnFixture
{
    /**
     * Some PHP builds ship without an OpenSSL config, which makes key generation fail with
     * "configuration file routines::no such file". A minimal config is enough for key generation, so
     * the fixture supplies one rather than skipping the cryptography it is meant to exercise.
     *
     * @return array<string, string>
     */
    private static function opensslOptions(): array
    {
        $configured = getenv('OPENSSL_CONF');

        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return ['config' => $configured];
        }

        $path = sys_get_temp_dir() . '/qa-openssl.cnf';

        if (!is_file($path)) {
            file_put_contents($path, "openssl_conf = default_conf\n[default_conf]\n");
        }

        return ['config' => $path];
    }
    private function __construct(
        private readonly mixed $privateKey,
        public readonly string $coseKey,
        public readonly int $algorithm,
    ) {
    }

    public static function es256(): self
    {
        $key = openssl_pkey_new(array_merge(self::opensslOptions(), [
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]));

        if ($key === false) {
            throw new RuntimeException('Could not generate an EC key.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Could not read the EC key.');
        }

        $cose = CborEncoder::map([
            1 => 2,
            3 => -7,
            -1 => 1,
            // COSE requires fixed-width 32-byte coordinates; OpenSSL returns them without leading
            // zeroes, so a coordinate starting with 0x00 is 31 bytes on some platforms.
            -2 => str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT),
            -3 => str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT),
        ]);

        return new self($key, $cose, -7);
    }

    public static function rs256(): self
    {
        $key = openssl_pkey_new(array_merge(self::opensslOptions(), [
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]));

        if ($key === false) {
            throw new RuntimeException('Could not generate an RSA key.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || !isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new RuntimeException('Could not read the RSA key.');
        }

        $cose = CborEncoder::map([
            1 => 3,
            3 => -257,
            -1 => $details['rsa']['n'],
            -2 => $details['rsa']['e'],
        ]);

        return new self($key, $cose, -257);
    }

    /**
     * @param array<string, mixed> $clientData
     */
    public function clientDataJson(string $type, string $challenge, string $origin, array $clientData = []): string
    {
        return (string) json_encode(array_merge([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $origin,
        ], $clientData), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function authenticatorData(
        string $rpId,
        int $flags,
        int $signCount,
        ?string $credentialId = null,
    ): string {
        $data = hash('sha256', $rpId, true) . chr($flags & 0xFF) . pack('N', $signCount);

        if ($credentialId !== null) {
            $data .= str_repeat("\x00", 16) . pack('n', strlen($credentialId)) . $credentialId . $this->coseKey;
        }

        return $data;
    }

    public function attestationObject(string $authData): string
    {
        return CborEncoder::map([
            'fmt' => 'none',
            'attStmt' => [],
            'authData' => $authData,
        ]);
    }

    public function sign(string $data): string
    {
        if (openssl_sign($data, $signature, $this->privateKey, OPENSSL_ALGO_SHA256) !== true) {
            throw new RuntimeException('Could not sign the fixture data.');
        }

        return $signature;
    }

    public function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
