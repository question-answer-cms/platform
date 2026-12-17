<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

/**
 * Install/build-time extension discovery for extensions/ (EXT-001).
 *
 * Security & performance invariant (FRAMEWORK_PERFORMANCE.md / EXT-001):
 * - Directory scanning is permitted ONLY during privileged install/build operations
 *   ($isInstallTime === true). Calling discover() on the request path fails closed.
 * - Rejects symlink escapes outside extensions/, missing manifests, schema violations,
 *   incompatible core/PHP constraints, and duplicate extension IDs with explicit reasons.
 */
final class ExtensionDiscovery
{
    private readonly ExtensionManifestValidator $validator;

    public function __construct(?ExtensionManifestValidator $validator = null)
    {
        $this->validator = $validator ?? new ExtensionManifestValidator();
    }

    /**
     * Discover and validate extension manifests under $extensionsDir during install/build time.
     *
     * @throws ManifestRejected When called outside install time or when $extensionsDir is invalid.
     */
    public function discover(
        string $extensionsDir,
        string $coreVersion,
        string $phpVersion,
        bool $isInstallTime = false,
    ): DiscoveryResult {
        if (!$isInstallTime) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_REQUEST_TIME_FORBIDDEN,
                'extension discovery is only permitted at install/build time, never on the request path'
            );
        }

        $realBase = realpath($extensionsDir);
        if ($realBase === false || !is_dir($realBase)) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INVALID_DIRECTORY,
                sprintf('extensions directory "%s" does not exist', $extensionsDir)
            );
        }

        $entries = scandir($realBase);
        if ($entries === false) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_INVALID_DIRECTORY,
                sprintf('unable to read extensions directory "%s"', $extensionsDir)
            );
        }

        sort($entries);

        $discovered = [];
        $refused = [];
        $seenIds = [];
        $normalizedBase = rtrim(str_replace('\\', '/', $realBase), '/') . '/';

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $candidatePath = $realBase . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($candidatePath)) {
                continue;
            }

            $realEntry = realpath($candidatePath);
            $normalizedEntry = $realEntry === false ? '' : rtrim(str_replace('\\', '/', $realEntry), '/') . '/';

            if ($realEntry === false || !str_starts_with($normalizedEntry, $normalizedBase)) {
                $refused[$entry] = ManifestRejected::because(
                    ManifestRejected::REASON_SYMLINK_ESCAPE,
                    sprintf('extension directory "%s" resolves outside extensions/', $entry)
                );
                continue;
            }

            $manifestPath = $realEntry . DIRECTORY_SEPARATOR . 'extension.json';
            if (!is_file($manifestPath)) {
                $refused[$entry] = ManifestRejected::because(
                    ManifestRejected::REASON_INVALID_DIRECTORY,
                    sprintf('missing extension.json in "%s"', $entry)
                );
                continue;
            }

            $realManifest = realpath($manifestPath);
            $normalizedManifest = $realManifest === false ? '' : str_replace('\\', '/', $realManifest);
            if ($realManifest === false || !str_starts_with($normalizedManifest, $normalizedEntry)) {
                $refused[$entry] = ManifestRejected::because(
                    ManifestRejected::REASON_SYMLINK_ESCAPE,
                    sprintf('extension.json in "%s" resolves outside its extension directory', $entry)
                );
                continue;
            }

            $json = file_get_contents($realManifest);
            if (!is_string($json)) {
                $refused[$entry] = ManifestRejected::because(
                    ManifestRejected::REASON_INVALID_JSON,
                    sprintf('unable to read extension.json in "%s"', $entry)
                );
                continue;
            }

            try {
                $manifest = $this->validator->validateJson($json, $coreVersion, $phpVersion);
            } catch (ManifestRejected $e) {
                $refused[$entry] = $e;
                continue;
            }

            if (isset($seenIds[$manifest->id])) {
                $refused[$entry] = ManifestRejected::because(
                    ManifestRejected::REASON_DUPLICATE_ID,
                    sprintf(
                        'duplicate extension id "%s" (already declared in "%s")',
                        $manifest->id,
                        $seenIds[$manifest->id]
                    )
                );
                continue;
            }

            $seenIds[$manifest->id] = $entry;
            $discovered[] = new DiscoveredExtension($manifest, $realEntry, $realManifest);
        }

        return new DiscoveryResult($discovered, $refused);
    }
}
