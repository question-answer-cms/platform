<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * Validates extension.json manifests against extension.manifest.schema.json into ExtensionManifest
 * and checks core and PHP runtime compatibility at install time (EXT-001).
 */
final class ExtensionManifestValidator
{
    public const MAX_MANIFEST_BYTES = 65536;

    private const ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*\/[a-z0-9]+(?:-[a-z0-9]+)*$/';
    private const LICENSE_PATTERN = '/^[A-Za-z0-9.+-]{1,64}$/';
    private const ENTRYPOINT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';
    private const CAPABILITY_PATTERN = '/^[a-z0-9]+(?:[.:_-][a-z0-9]+)*$/';
    private const CONTROL_OR_BIDI_PATTERN = '/[\x00-\x1F\x7F\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** @var list<string> */
    private const ALLOWED_KEYS = [
        'id',
        'name',
        'version',
        'type',
        'core',
        'php',
        'license',
        'entrypoint',
        'dependencies',
        'capabilities',
    ];

    /** @var list<string> */
    private const REQUIRED_KEYS = [
        'id',
        'name',
        'version',
        'type',
        'core',
        'php',
        'license',
    ];

    public static function schemaPath(): string
    {
        return __DIR__ . '/extension.manifest.schema.json';
    }

    /**
     * Parse and validate a raw extension.json string into an immutable ExtensionManifest.
     *
     * @throws ManifestRejected When JSON is invalid, breaks schema rules, or is incompatible.
     */
    public function validateJson(string $json, string $coreVersion, string $phpVersion): ExtensionManifest
    {
        if (strlen($json) > self::MAX_MANIFEST_BYTES) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INVALID_JSON,
                sprintf('manifest exceeds %d bytes', self::MAX_MANIFEST_BYTES)
            );
        }

        try {
            $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INVALID_JSON,
                'malformed JSON: ' . $e->getMessage()
            );
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                'manifest root must be a JSON object'
            );
        }

        /** @var array<string, mixed> $decoded */
        return $this->validateArray($decoded, $coreVersion, $phpVersion);
    }

    /**
     * Validate a decoded manifest array into an immutable ExtensionManifest.
     *
     * @param array<string, mixed> $data
     *
     * @throws ManifestRejected When schema or compatibility checks fail.
     */
    public function validateArray(array $data, string $coreVersion, string $phpVersion): ExtensionManifest
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('unknown manifest property "%s"', $key)
                );
            }
        }

        foreach (self::REQUIRED_KEYS as $required) {
            if (!array_key_exists($required, $data)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('missing required property "%s"', $required)
                );
            }
        }

        $id = $this->requireString($data['id'], 'id', 3, 100);
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid extension id "%s"; expected vendor/name slug', $id)
            );
        }

        $name = $this->requireString($data['name'], 'name', 1, 120);
        if (preg_match(self::CONTROL_OR_BIDI_PATTERN, $name) === 1) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                'name must not contain control or bidirectional override characters'
            );
        }

        $version = $this->requireString($data['version'], 'version', 5, 64);
        if (!VersionConstraint::isValidSemver($version)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid semantic version "%s"', $version)
            );
        }

        $type = $this->requireString($data['type'], 'type', 1, 32);
        if (!in_array($type, ExtensionManifest::VALID_TYPES, true)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('unsupported extension type "%s"', $type)
            );
        }

        $coreConstraint = $this->requireString($data['core'], 'core', 1, 64);
        if (!VersionConstraint::isValid($coreConstraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid core constraint "%s"', $coreConstraint)
            );
        }

        $phpConstraint = $this->requireString($data['php'], 'php', 1, 64);
        if (!VersionConstraint::isValid($phpConstraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid php constraint "%s"', $phpConstraint)
            );
        }

        $license = $this->requireString($data['license'], 'license', 1, 64);
        if (preg_match(self::LICENSE_PATTERN, $license) !== 1) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid license identifier "%s"', $license)
            );
        }

        $entrypoint = $this->validateEntrypoint($data['entrypoint'] ?? null, $type);
        $dependencies = $this->validateDependencies($data['dependencies'] ?? [], $id);
        $capabilities = $this->validateCapabilities($data['capabilities'] ?? []);

        if (!VersionConstraint::matches($coreVersion, $coreConstraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INCOMPATIBLE_CORE,
                sprintf('requires core "%s", running "%s"', $coreConstraint, $coreVersion)
            );
        }

        if (!VersionConstraint::matches($phpVersion, $phpConstraint)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INCOMPATIBLE_PHP,
                sprintf('requires PHP "%s", running "%s"', $phpConstraint, $phpVersion)
            );
        }

        return new ExtensionManifest(
            id: $id,
            name: $name,
            version: $version,
            type: $type,
            coreConstraint: $coreConstraint,
            phpConstraint: $phpConstraint,
            license: $license,
            entrypoint: $entrypoint,
            dependencies: $dependencies,
            capabilities: $capabilities,
        );
    }

    private function requireString(mixed $value, string $field, int $minLen, int $maxLen): string
    {
        if (!is_string($value)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('property "%s" must be a string', $field)
            );
        }

        $len = strlen($value);
        if ($len < $minLen || $len > $maxLen) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('property "%s" length must be between %d and %d bytes', $field, $minLen, $maxLen)
            );
        }

        return $value;
    }

    private function validateEntrypoint(mixed $raw, string $type): ?string
    {
        if ($type === 'languages') {
            if ($raw !== null) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT,
                    'language packs are data-only and must not declare an entrypoint'
                );
            }

            return null;
        }

        if (!is_string($raw) || $raw === '') {
            throw ManifestRejected::because(
                ManifestRejected::REASON_MISSING_ENTRYPOINT,
                sprintf('executable extension type "%s" requires a PHP entrypoint class', $type)
            );
        }

        if (strlen($raw) > 200 || preg_match(self::ENTRYPOINT_PATTERN, $raw) !== 1) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('invalid entrypoint class name "%s"', $raw)
            );
        }

        return $raw;
    }

    /**
     * @return array<string, string>
     */
    private function validateDependencies(mixed $raw, string $selfId): array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                'dependencies must be an object mapping extension IDs to version constraints'
            );
        }

        $dependencies = [];

        foreach ($raw as $depId => $constraint) {
            if (!is_string($depId) || preg_match(self::ID_PATTERN, $depId) !== 1) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('invalid dependency id "%s"', (string) $depId)
                );
            }

            if ($depId === $selfId) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('extension "%s" cannot depend on itself', $selfId)
                );
            }

            if (!is_string($constraint) || !VersionConstraint::isValid($constraint)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('invalid constraint for dependency "%s"', $depId)
                );
            }

            $dependencies[$depId] = $constraint;
        }

        return $dependencies;
    }

    /**
     * @return list<string>
     */
    private function validateCapabilities(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                'capabilities must be a list of strings'
            );
        }

        if (count($raw) > 32) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                'capabilities list may contain at most 32 entries'
            );
        }

        $capabilities = [];

        foreach ($raw as $capability) {
            if (
                !is_string($capability)
                || strlen($capability) > 64
                || preg_match(self::CAPABILITY_PATTERN, $capability) !== 1
            ) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    'each capability must be a valid lowercase identifier'
                );
            }

            if (in_array($capability, $capabilities, true)) {
                throw ManifestRejected::because(
                    ManifestRejected::REASON_SCHEMA_VIOLATION,
                    sprintf('duplicate capability "%s"', $capability)
                );
            }

            $capabilities[] = $capability;
        }

        return $capabilities;
    }
}
