<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use InvalidArgumentException;
use JsonException;
use QuestionAnswer\Contracts\Security\PasskeyVerifier;
use RuntimeException;

/**
 * WebAuthn / FIDO2 ceremony verification.
 *
 * The checks are deliberately exact rather than forgiving:
 *
 * - **The challenge must match byte for byte** after base64url decoding, so a replayed assertion from
 *   an earlier ceremony is refused. The caller is responsible for storing it once and deleting it —
 *   single use lives in the session, not here.
 * - **The origin must match exactly**, not by suffix: `https://evil.example.com` must not satisfy
 *   `https://example.com`.
 * - **The RP ID hash must equal `sha256(expectedRpId)`**, which is what binds a credential to this site.
 * - **User verification is enforced when asked for.** A discoverable passkey is a password replacement,
 *   so a possession-only assertion is refused; a security key used as a second factor may allow UP only.
 * - **A signature counter that does not strictly increase is a clone signal** and is refused whenever
 *   either side is non-zero, per the WebAuthn guidance.
 *
 * Attestation is parsed but **not validated**: the `fmt` and `attStmt` are ignored. That is a deliberate
 * scope limit — this deployment does not require a trusted authenticator model, and pretending to
 * verify attestation without a trust store would be worse than saying it is not done.
 */
final class WebAuthnPasskeyVerifier implements PasskeyVerifier
{
    private const FLAG_UP = 0x01;

    private const FLAG_UV = 0x04;

    private const FLAG_BE = 0x08;

    private const FLAG_BS = 0x10;

    private const FLAG_AT = 0x40;

    private const FLAG_ED = 0x80;

    public function createChallenge(): string
    {
        return $this->base64UrlEncode(random_bytes(32));
    }

    public function verifyRegistration(
        string $clientDataJson,
        string $attestationObject,
        string $expectedChallenge,
        string $expectedOrigin,
        string $expectedRpId,
        bool $requireUserVerification = true,
    ): array {
        $clientData = $this->verifyClientData($clientDataJson, 'webauthn.create', $expectedChallenge, $expectedOrigin);

        unset($clientData);

        $attestation = CborDecoder::decode($attestationObject);

        if (!is_array($attestation) || !isset($attestation['authData']) || !is_string($attestation['authData'])) {
            throw new InvalidArgumentException('The attestation object has no authData.');
        }

        $authData = $attestation['authData'];
        [$flags, $signCount] = $this->verifyAuthenticatorData($authData, $expectedRpId, $requireUserVerification);

        if (($flags & self::FLAG_AT) === 0) {
            throw new RuntimeException('The registration has no attested credential data.');
        }

        if (($flags & self::FLAG_ED) !== 0) {
            // Extension data would need its own length prefix to find the COSE key's end; refusing is
            // safer than guessing where the key stops.
            throw new RuntimeException('Registrations with extension data are not supported.');
        }

        $offset = 37;
        $length = strlen($authData);

        if ($offset + 18 > $length) {
            throw new InvalidArgumentException('The attested credential data is truncated.');
        }

        $credentialIdLength = (ord($authData[$offset + 16]) << 8) | ord($authData[$offset + 17]);
        $offset += 18;

        if ($credentialIdLength < 16 || $credentialIdLength > 1023 || $offset + $credentialIdLength >= $length) {
            throw new InvalidArgumentException('The credential id length is not plausible.');
        }

        $credentialId = substr($authData, $offset, $credentialIdLength);
        $offset += $credentialIdLength;

        $publicKeyCose = substr($authData, $offset);
        $key = CoseKey::fromCose($publicKeyCose);

        return [
            'credentialId' => $this->base64UrlEncode($credentialId),
            'publicKeyCose' => $publicKeyCose,
            'algorithm' => $key->algorithm,
            'signCount' => $signCount,
            'backupEligible' => ($flags & self::FLAG_BE) !== 0,
            'backupState' => ($flags & self::FLAG_BS) !== 0,
            'userVerified' => ($flags & self::FLAG_UV) !== 0,
        ];
    }

    public function verifyAssertion(
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $publicKeyCose,
        int $storedSignCount,
        string $expectedChallenge,
        string $expectedOrigin,
        string $expectedRpId,
        bool $requireUserVerification = true,
    ): array {
        $clientData = $this->verifyClientData($clientDataJson, 'webauthn.get', $expectedChallenge, $expectedOrigin);
        unset($clientData);

        [$flags, $signCount] = $this->verifyAuthenticatorData($authenticatorData, $expectedRpId, $requireUserVerification);

        if (($flags & self::FLAG_AT) !== 0) {
            throw new RuntimeException('An assertion must not carry attested credential data.');
        }

        $key = CoseKey::fromCose($publicKeyCose);

        if (!$key->verify($authenticatorData . hash('sha256', $clientDataJson, true), $signature)) {
            throw new RuntimeException('The assertion signature is not valid.');
        }

        // Clone detection, per the WebAuthn guidance: a counter that does not strictly increase while
        // either side is non-zero means two authenticators may share the private key.
        if (($storedSignCount !== 0 || $signCount !== 0) && $signCount <= $storedSignCount) {
            throw new RuntimeException('The signature counter did not increase; the authenticator may be cloned.');
        }

        return [
            'signCount' => $signCount,
            'backupState' => ($flags & self::FLAG_BS) !== 0,
            'userVerified' => ($flags & self::FLAG_UV) !== 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyClientData(string $json, string $type, string $expectedChallenge, string $expectedOrigin): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('clientDataJSON is not valid JSON.');
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('clientDataJSON must be a JSON object.');
        }

        if (($decoded['type'] ?? null) !== $type) {
            throw new RuntimeException('The ceremony type is not ' . $type . '.');
        }

        $challenge = $decoded['challenge'] ?? null;

        if (!is_string($challenge) || !hash_equals($expectedChallenge, $challenge)) {
            throw new RuntimeException('The challenge does not match this ceremony.');
        }

        if (($decoded['origin'] ?? null) !== $expectedOrigin) {
            throw new RuntimeException('The origin does not match this site.');
        }

        return $decoded;
    }

    /**
     * @return array{int, int} Flags and signature counter.
     */
    private function verifyAuthenticatorData(string $authData, string $expectedRpId, bool $requireUserVerification): array
    {
        if (strlen($authData) < 37) {
            throw new InvalidArgumentException('authenticatorData is truncated.');
        }

        if (!hash_equals(hash('sha256', $expectedRpId, true), substr($authData, 0, 32))) {
            throw new RuntimeException('The RP ID hash does not match this site.');
        }

        $flags = ord($authData[32]);

        if (($flags & self::FLAG_UP) === 0) {
            throw new RuntimeException('The authenticator did not assert user presence.');
        }

        if ($requireUserVerification && ($flags & self::FLAG_UV) === 0) {
            throw new RuntimeException('The authenticator did not verify the user.');
        }

        $signCount = (ord($authData[33]) << 24)
            | (ord($authData[34]) << 16)
            | (ord($authData[35]) << 8)
            | ord($authData[36]);

        return [$flags, $signCount];
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
