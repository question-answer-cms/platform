<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use JsonException;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Verifies Ed25519-signed release metadata against a pinned keyring, enforcing expiry
 * and minimum core/PHP version constraints (UPD-001, SEC-G-01).
 */
final class SignedReleaseMetadataVerifier
{
    public const MAX_ENVELOPE_BYTES = 131072;
    public const MAX_PACKAGE_BYTES = 268435456;

    private const SEMVER_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/';
    private const SHA256_PATTERN = '/^[0-9a-f]{64}$/';
    private const SIG_HEX_PATTERN = '/^[0-9a-f]{128}$/i';

    private readonly Ed25519ReleaseVerifier $verifier;

    public function __construct(
        private readonly TrustedReleaseKeyring $keyring,
        ?Ed25519ReleaseVerifier $verifier = null,
        private readonly ?AuditLogger $audit = null,
    ) {
        $this->verifier = $verifier ?? new SodiumEd25519ReleaseVerifier();
    }

    /**
     * Parse and verify a signed release metadata envelope JSON string.
     *
     * Expected envelope format:
     *   {"keyId": "...", "signature": "<128-hex>", "payload": "<canonical JSON string>"}
     *
     * @throws ReleaseMetadataRejected
     */
    public function verify(
        string $rawEnvelopeJson,
        int $now,
        ?string $currentCoreVersion = null,
        ?string $currentPhpVersion = null,
    ): ReleaseMetadata {
        if (strlen($rawEnvelopeJson) > self::MAX_ENVELOPE_BYTES) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_INVALID_JSON,
                'signed metadata envelope exceeds maximum size',
            );
        }

        $envelope = $this->decodeJsonObject($rawEnvelopeJson, 'envelope');

        $keyId = $envelope['keyId'] ?? null;
        $signatureHex = $envelope['signature'] ?? null;
        $payloadRaw = $envelope['payload'] ?? null;

        if (!is_string($keyId) || !is_string($signatureHex) || !is_string($payloadRaw)) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                'envelope must contain string keyId, signature, and payload fields',
            );
        }

        try {
            $key = $this->keyring->resolveActive($keyId, $now);
        } catch (ReleaseMetadataRejected $e) {
            $this->audit?->record('updater.metadata.verify', null, 'release_key', $keyId, 'denied', [
                'reason' => $e->reasonCode,
            ]);

            throw $e;
        }

        if (preg_match(self::SIG_HEX_PATTERN, $signatureHex) !== 1) {
            $this->audit?->record('updater.metadata.verify', null, 'release_key', $keyId, 'denied', [
                'reason' => ReleaseMetadataRejected::REASON_INVALID_SIGNATURE,
            ]);

            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_INVALID_SIGNATURE,
                'signature must be 128 hexadecimal characters (64-byte Ed25519 signature)',
            );
        }

        $signatureBytes = hex2bin($signatureHex);
        if (
            $signatureBytes === false
            || !$this->verifier->verify($payloadRaw, $signatureBytes, $key->publicKeyBytes())
        ) {
            $this->audit?->record('updater.metadata.verify', null, 'release_key', $keyId, 'denied', [
                'reason' => ReleaseMetadataRejected::REASON_INVALID_SIGNATURE,
            ]);

            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_INVALID_SIGNATURE,
                'Ed25519 signature verification failed',
            );
        }

        $payload = $this->decodeJsonObject($payloadRaw, 'payload');

        $version = $this->requireSemver($payload, 'version');
        $minCore = $this->requireSemver($payload, 'minCoreVersion');
        $minPhp = $this->requireSemver($payload, 'minPhpVersion');

        $sha256 = $payload['sha256'] ?? null;
        if (!is_string($sha256) || preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                'sha256 must be 64 lowercase hexadecimal characters',
            );
        }

        $sizeBytes = $payload['sizeBytes'] ?? null;
        if (!is_int($sizeBytes) || $sizeBytes <= 0 || $sizeBytes > self::MAX_PACKAGE_BYTES) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                'sizeBytes must be a positive integer within package limits',
            );
        }

        $expiresAt = $payload['expiresAt'] ?? null;
        if (!is_int($expiresAt) || $expiresAt <= 0) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                'expiresAt must be a positive UNIX timestamp',
            );
        }

        if ($now >= $expiresAt) {
            $this->audit?->record('updater.metadata.verify', null, 'release', $version, 'denied', [
                'reason' => ReleaseMetadataRejected::REASON_EXPIRED_METADATA,
            ]);

            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_EXPIRED_METADATA,
                sprintf('release metadata for %s expired at %d (now=%d)', $version, $expiresAt, $now),
            );
        }

        $downloadUrl = $payload['downloadUrl'] ?? null;
        if (!is_string($downloadUrl) || !str_starts_with($downloadUrl, 'https://')) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                'downloadUrl must be an https:// URL',
            );
        }

        if ($currentCoreVersion !== null && version_compare($currentCoreVersion, $minCore, '<')) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_INCOMPATIBLE_CORE,
                sprintf('release %s requires core >= %s (running %s)', $version, $minCore, $currentCoreVersion),
            );
        }

        if ($currentPhpVersion !== null && version_compare($currentPhpVersion, $minPhp, '<')) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_INCOMPATIBLE_PHP,
                sprintf('release %s requires PHP >= %s (running %s)', $version, $minPhp, $currentPhpVersion),
            );
        }

        $releaseNotes = is_string($payload['releaseNotes'] ?? null) ? $payload['releaseNotes'] : '';

        $this->audit?->record('updater.metadata.verify', null, 'release', $version, 'success', [
            'key_id' => $keyId,
        ]);

        return new ReleaseMetadata(
            version: $version,
            minCoreVersion: $minCore,
            minPhpVersion: $minPhp,
            sha256: $sha256,
            sizeBytes: $sizeBytes,
            expiresAt: $expiresAt,
            downloadUrl: $downloadUrl,
            keyId: $keyId,
            releaseNotes: $releaseNotes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $raw, string $label): array
    {
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_INVALID_JSON,
                sprintf('malformed %s JSON: %s', $label, $e->getMessage()),
            );
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                sprintf('%s root must be a JSON object', $label),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireSemver(array $payload, string $field): string
    {
        $val = $payload[$field] ?? null;
        if (!is_string($val) || preg_match(self::SEMVER_PATTERN, $val) !== 1) {
            throw ReleaseMetadataRejected::because(
                ReleaseMetadataRejected::REASON_SCHEMA_VIOLATION,
                sprintf('field "%s" must be a valid semver string', $field),
            );
        }

        return $val;
    }
}
