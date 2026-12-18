<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Modules\Installer\Ed25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\ReleaseMetadataRejected;
use QuestionAnswer\Modules\Installer\SignedReleaseMetadataVerifier;
use QuestionAnswer\Modules\Installer\SodiumEd25519ReleaseVerifier;
use QuestionAnswer\Modules\Installer\TrustedReleaseKey;
use QuestionAnswer\Modules\Installer\TrustedReleaseKeyring;

/**
 * Positive and fail-closed negative tests for Ed25519 signed release metadata and
 * pinned key rotation (UPD-001, SEC-G-01).
 */
final class SignedReleaseMetadataTest extends TestCase
{
    public function testValidSignedReleaseMetadataVerifiesAndReturnsImmutableMetadata(): void
    {
        $now = 1_800_000_000;
        $pubHex = str_repeat('11', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $pubHex)]);
        $audit = $this->recordingAudit();
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier(), $audit);

        $payload = $this->samplePayloadJson($now + 3600);
        $envelope = $this->signedEnvelope('release-2026', $pubHex, $payload);

        $meta = $verifier->verify($envelope, $now, '0.4.0', '8.5.0');

        self::assertSame('0.5.0', $meta->version);
        self::assertSame('0.4.0', $meta->minCoreVersion);
        self::assertSame('8.5.0', $meta->minPhpVersion);
        self::assertSame(str_repeat('a', 64), $meta->sha256);
        self::assertSame(4_194_304, $meta->sizeBytes);
        self::assertSame($now + 3600, $meta->expiresAt);
        self::assertSame('https://releases.questionanswer.dev/qa-cms-0.5.0.zip', $meta->downloadUrl);
        self::assertSame('release-2026', $meta->keyId);
    }

    public function testFailClosedRefusesUnknownKey(): void
    {
        $now = 1_800_000_000;
        $knownHex = str_repeat('11', 32);
        $unknownHex = str_repeat('22', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $knownHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());

        $envelope = $this->signedEnvelope('attacker-key', $unknownHex, $this->samplePayloadJson($now + 3600));

        try {
            $verifier->verify($envelope, $now);
            self::fail('Unknown key must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_UNKNOWN_KEY, $e->reasonCode);
        }
    }

    public function testFailClosedRefusesBadSignatureAndTamperedPayload(): void
    {
        $now = 1_800_000_000;
        $pubHex = str_repeat('11', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $pubHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());

        // 1. Corrupt signature bytes
        $badSigEnvelope = json_encode([
            'keyId' => 'release-2026',
            'signature' => str_repeat('00', 64),
            'payload' => $this->samplePayloadJson($now + 3600),
        ], JSON_THROW_ON_ERROR);

        try {
            $verifier->verify($badSigEnvelope, $now);
            self::fail('Bad signature must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_INVALID_SIGNATURE, $e->reasonCode);
        }

        // 2. Payload tampered after signing
        $originalPayload = $this->samplePayloadJson($now + 3600);
        $sig = $this->deterministicSign($originalPayload, hex2bin($pubHex) ?: '');
        $tamperedEnvelope = json_encode([
            'keyId' => 'release-2026',
            'signature' => bin2hex($sig),
            'payload' => str_replace('0.5.0', '0.5.9', $originalPayload),
        ], JSON_THROW_ON_ERROR);

        try {
            $verifier->verify($tamperedEnvelope, $now);
            self::fail('Tampered payload must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_INVALID_SIGNATURE, $e->reasonCode);
        }
    }

    public function testFailClosedRefusesExpiredMetadata(): void
    {
        $now = 1_800_000_000;
        $pubHex = str_repeat('11', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $pubHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());

        $expiredEnvelope = $this->signedEnvelope('release-2026', $pubHex, $this->samplePayloadJson($now));

        try {
            $verifier->verify($expiredEnvelope, $now);
            self::fail('Expired metadata must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_EXPIRED_METADATA, $e->reasonCode);
        }
    }

    public function testKeyRotationOverlapWindowAndRevocation(): void
    {
        $now = 1_800_000_000;
        $oldHex = str_repeat('11', 32);
        $newHex = str_repeat('22', 32);

        $initial = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $oldHex)]);
        $rotated = $initial->rotate(
            newKey: new TrustedReleaseKey('release-2027', $newHex, notBefore: $now),
            retireKeyId: 'release-2026',
            graceUntil: $now + 86400,
        );

        $verifier = new SignedReleaseMetadataVerifier($rotated, $this->deterministicVerifier());
        $payload = $this->samplePayloadJson($now + 200000);
        $oldEnvelope = $this->signedEnvelope('release-2026', $oldHex, $payload);
        $newEnvelope = $this->signedEnvelope('release-2027', $newHex, $payload);

        // During overlap window: both old and new keys succeed
        self::assertSame('release-2026', $verifier->verify($oldEnvelope, $now + 1000)->keyId);
        self::assertSame('release-2027', $verifier->verify($newEnvelope, $now + 1000)->keyId);

        // After grace window expires: old key is refused, new key continues to succeed
        self::assertSame('release-2027', $verifier->verify($newEnvelope, $now + 86401)->keyId);

        try {
            $verifier->verify($oldEnvelope, $now + 86401);
            self::fail('Retired key past grace period must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_REVOKED_KEY, $e->reasonCode);
        }

        // Immediate revocation fails closed even within grace period
        $revokedVerifier = new SignedReleaseMetadataVerifier($rotated->revoke('release-2027'), $this->deterministicVerifier());
        try {
            $revokedVerifier->verify($newEnvelope, $now + 10);
            self::fail('Revoked key must be refused immediately.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_REVOKED_KEY, $e->reasonCode);
        }
    }

    public function testFailClosedRefusesIncompatibleCoreOrPhpMinimumVersion(): void
    {
        $now = 1_800_000_000;
        $pubHex = str_repeat('11', 32);
        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('release-2026', $pubHex)]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, $this->deterministicVerifier());
        $envelope = $this->signedEnvelope('release-2026', $pubHex, $this->samplePayloadJson($now + 3600));

        try {
            $verifier->verify($envelope, $now, '0.3.0', '8.5.0');
            self::fail('Core version below minCoreVersion must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_INCOMPATIBLE_CORE, $e->reasonCode);
        }

        try {
            $verifier->verify($envelope, $now, '0.4.0', '8.4.9');
            self::fail('PHP version below minPhpVersion must be refused.');
        } catch (ReleaseMetadataRejected $e) {
            self::assertSame(ReleaseMetadataRejected::REASON_INCOMPATIBLE_PHP, $e->reasonCode);
        }
    }

    public function testRealSodiumEd25519RoundTripWhenExtensionIsLoaded(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped('ext-sodium is not enabled in this local PHP runtime (verified in CI).');
        }

        $now = 1_800_000_000;
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $keyring = new TrustedReleaseKeyring([new TrustedReleaseKey('sodium-2026', bin2hex($publicKey))]);
        $verifier = new SignedReleaseMetadataVerifier($keyring, new SodiumEd25519ReleaseVerifier());

        $payload = $this->samplePayloadJson($now + 3600);
        $signature = sodium_crypto_sign_detached($payload, $secretKey);
        $envelope = json_encode([
            'keyId' => 'sodium-2026',
            'signature' => bin2hex($signature),
            'payload' => $payload,
        ], JSON_THROW_ON_ERROR);

        $meta = $verifier->verify($envelope, $now, '0.4.0', '8.5.0');
        self::assertSame('0.5.0', $meta->version);
    }

    private function samplePayloadJson(int $expiresAt): string
    {
        return json_encode([
            'version' => '0.5.0',
            'minCoreVersion' => '0.4.0',
            'minPhpVersion' => '8.5.0',
            'sha256' => str_repeat('a', 64),
            'sizeBytes' => 4_194_304,
            'expiresAt' => $expiresAt,
            'downloadUrl' => 'https://releases.questionanswer.dev/qa-cms-0.5.0.zip',
            'releaseNotes' => 'Signed atomic updater release.',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function signedEnvelope(string $keyId, string $pubHex, string $payload): string
    {
        $pubBytes = hex2bin($pubHex);
        self::assertIsString($pubBytes);
        $sig = $this->deterministicSign($payload, $pubBytes);

        return json_encode([
            'keyId' => $keyId,
            'signature' => bin2hex($sig),
            'payload' => $payload,
        ], JSON_THROW_ON_ERROR);
    }

    private function deterministicSign(string $message, string $publicKeyBytes): string
    {
        $halfA = hash_hmac('sha256', 'a:' . $message, $publicKeyBytes, true);
        $halfB = hash_hmac('sha256', 'b:' . $message, $publicKeyBytes, true);

        return $halfA . $halfB;
    }

    private function deterministicVerifier(): Ed25519ReleaseVerifier
    {
        return new class () implements Ed25519ReleaseVerifier {
            public function verify(string $message, string $signatureBytes, string $publicKeyBytes): bool
            {
                if (strlen($signatureBytes) !== 64 || strlen($publicKeyBytes) !== 32) {
                    return false;
                }

                $expected = hash_hmac('sha256', 'a:' . $message, $publicKeyBytes, true)
                    . hash_hmac('sha256', 'b:' . $message, $publicKeyBytes, true);

                return hash_equals($expected, $signatureBytes);
            }
        };
    }

    private function recordingAudit(): AuditLogger
    {
        return new class () implements AuditLogger {
            /** @var list<array<string, mixed>> */
            public array $events = [];

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                $this->events[] = [
                    'action' => $action,
                    'actorUserId' => $actorUserId,
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                    'outcome' => $outcome,
                    'metadata' => $metadata,
                ];
            }
        };
    }
}
