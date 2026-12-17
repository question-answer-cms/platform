<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Contracts\Security\AuditLogger;

/**
 * Recovery safe-mode guard controlled by config/safe_mode.lock (EXT-006 / FRAMEWORK_ARCHITECTURE.md).
 *
 * When config/safe_mode.lock exists, the runtime boots core-only artifacts without loading
 * any third-party extensions so an administrator can recover from a broken extension.
 */
final class SafeModeBootGuard
{
    public const LOCK_RELATIVE_PATH = 'config/safe_mode.lock';

    public function __construct(
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    public function lockPath(string $projectRoot): string
    {
        return rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'safe_mode.lock';
    }

    public function isSafeModeActive(string $projectRoot): bool
    {
        return is_file($this->lockPath($projectRoot));
    }

    /**
     * Filter extensions for boot: returns an empty list when config/safe_mode.lock is present.
     *
     * @param list<ExtensionManifest> $activeExtensions
     *
     * @return array{safeMode: bool, extensions: list<ExtensionManifest>}
     */
    public function filterExtensionsForBoot(string $projectRoot, array $activeExtensions): array
    {
        if ($this->isSafeModeActive($projectRoot)) {
            return [
                'safeMode' => true,
                'extensions' => [],
            ];
        }

        return [
            'safeMode' => false,
            'extensions' => $activeExtensions,
        ];
    }

    /**
     * Enable safe mode by writing config/safe_mode.lock (admin + step-up).
     *
     * @throws PackageRejected
     */
    public function enable(Actor $actor, string $projectRoot, string $reason, int $now): void
    {
        if (!$actor->isAuthenticated() || !$actor->hasRole('admin') || !$actor->hasValidSudo($now)) {
            throw PackageRejected::because(
                PackageRejected::REASON_ADMIN_STEP_UP_REQUIRED,
                'enabling safe mode requires an authenticated administrator with recent step-up verification'
            );
        }

        $path = $this->lockPath($projectRoot);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        file_put_contents(
            $path,
            sprintf("enabled_at=%s\nreason=%s\n", gmdate('Y-m-d\TH:i:s\Z', $now), trim($reason)),
            LOCK_EX
        );

        $this->audit?->record('extension.safe_mode_enabled', $actor->userId, 'system', self::LOCK_RELATIVE_PATH, 'success', [
            'reason' => trim($reason),
        ]);
    }

    /**
     * Disable safe mode by removing config/safe_mode.lock (admin + step-up).
     *
     * @throws PackageRejected
     */
    public function disable(Actor $actor, string $projectRoot, int $now): void
    {
        if (!$actor->isAuthenticated() || !$actor->hasRole('admin') || !$actor->hasValidSudo($now)) {
            throw PackageRejected::because(
                PackageRejected::REASON_ADMIN_STEP_UP_REQUIRED,
                'disabling safe mode requires an authenticated administrator with recent step-up verification'
            );
        }

        $path = $this->lockPath($projectRoot);
        if (is_file($path)) {
            unlink($path);
        }

        $this->audit?->record('extension.safe_mode_disabled', $actor->userId, 'system', self::LOCK_RELATIVE_PATH, 'success', []);
    }
}
