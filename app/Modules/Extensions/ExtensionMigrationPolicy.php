<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use QuestionAnswer\Contracts\Extension\ExtensionManifest;

/**
 * Resolves the manifest-declared uninstall migration policy for an extension (EXT-005).
 */
final class ExtensionMigrationPolicy
{
    public const CAPABILITY_ROLLBACK = 'migrations.rollback_on_uninstall';
    public const CAPABILITY_KEEP = 'migrations.keep_on_uninstall';

    public const POLICY_ROLLBACK = 'rollback';
    public const POLICY_KEEP = 'keep';

    /**
     * Determine whether an extension's migrations are rolled back or kept on uninstall.
     *
     * Defaults safely to "keep" when neither capability is declared so user data is never
     * silently dropped. Refuses manifests declaring both policies simultaneously.
     *
     * @throws ManifestRejected When conflicting policies are declared.
     */
    public static function forManifest(ExtensionManifest $manifest): string
    {
        $wantsRollback = in_array(self::CAPABILITY_ROLLBACK, $manifest->capabilities, true);
        $wantsKeep = in_array(self::CAPABILITY_KEEP, $manifest->capabilities, true);

        if ($wantsRollback && $wantsKeep) {
            throw ManifestRejected::because(
                ManifestRejected::REASON_SCHEMA_VIOLATION,
                sprintf('extension "%s" cannot declare both rollback and keep migration uninstall policies', $manifest->id)
            );
        }

        return $wantsRollback ? self::POLICY_ROLLBACK : self::POLICY_KEEP;
    }
}
