<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Installer;

use QuestionAnswer\Contracts\Security\PasswordHasher;
use RuntimeException;
use Throwable;

/**
 * Resumable installer orchestrating DB verification, migrations, first-admin creation
 * under the password policy with an MFA enrollment prompt, app key generation, and
 * 0600 configuration file writing (INS-003).
 */
final class DatabaseAndAdminInstaller
{
    public function __construct(
        private readonly InstallerProvisioner $provisioner,
        private readonly PasswordHasher $hasher,
        private readonly InstallStateJournal $journal,
        private readonly string $configDir,
    ) {
    }

    /**
     * Execute or resume installation from the last completed checkpoint.
     *
     * @throws InstallStepFailed When any step fails; journal preserves resumable state.
     */
    public function install(DatabaseInstallConfig $db, FirstAdminInput $admin): InstallResult
    {
        $state = $this->journal->read();
        $resumed = $state !== [];

        // Step 1: Test database connection (always verified on run/resume).
        try {
            $this->provisioner->testConnection($db);
        } catch (Throwable $e) {
            $this->recordFailure($state, InstallStepFailed::STEP_DB_CONNECT, $e->getMessage());

            throw new InstallStepFailed(
                InstallStepFailed::STEP_DB_CONNECT,
                'Database connection failed: ' . $e->getMessage(),
                true,
                $e,
            );
        }

        $state['db_verified'] = true;
        $state['last_failed_step'] = null;
        $state['last_error'] = null;
        $this->journal->write($state);

        // Step 2: Run schema migrations (skipped if already completed in prior run).
        $migrationsApplied = is_int($state['migrations_applied_count'] ?? null)
            ? $state['migrations_applied_count']
            : 0;

        if (($state['migrations_applied'] ?? false) !== true) {
            try {
                $migrationsApplied = $this->provisioner->runMigrations($db);
            } catch (Throwable $e) {
                $this->recordFailure($state, InstallStepFailed::STEP_MIGRATIONS, $e->getMessage());

                throw new InstallStepFailed(
                    InstallStepFailed::STEP_MIGRATIONS,
                    'Schema migration failed: ' . $e->getMessage(),
                    true,
                    $e,
                );
            }

            $state['migrations_applied'] = true;
            $state['migrations_applied_count'] = $migrationsApplied;
            $this->journal->write($state);
        }

        // Step 3: Create first administrator with hashed password and mandatory MFA prompt.
        $adminUserId = is_string($state['admin_user_id'] ?? null) ? $state['admin_user_id'] : '';

        if (($state['admin_created'] ?? false) !== true || $adminUserId === '') {
            try {
                $passwordHash = $this->hasher->hash($admin->password);
                $adminUserId = $this->provisioner->createFirstAdmin(
                    $db,
                    $admin->email,
                    $admin->handle,
                    $admin->displayName,
                    $passwordHash,
                );
            } catch (Throwable $e) {
                $this->recordFailure($state, InstallStepFailed::STEP_ADMIN_CREATE, $e->getMessage());

                throw new InstallStepFailed(
                    InstallStepFailed::STEP_ADMIN_CREATE,
                    'First administrator creation failed: ' . $e->getMessage(),
                    true,
                    $e,
                );
            }

            $state['admin_created'] = true;
            $state['admin_user_id'] = $adminUserId;
            $state['mfa_enrollment_required'] = true;
            $this->journal->write($state);
        }

        // Step 4: Generate 256-bit app key (persisted across resumes) and write config with 0600 perms.
        $appKey = is_string($state['app_key'] ?? null) && $state['app_key'] !== ''
            ? $state['app_key']
            : 'base64:' . base64_encode(random_bytes(32));

        $state['app_key'] = $appKey;
        $this->journal->write($state);

        try {
            $configPath = $this->writeConfigFile($db, $appKey);
        } catch (Throwable $e) {
            $this->recordFailure($state, InstallStepFailed::STEP_CONFIG_WRITE, $e->getMessage());

            throw new InstallStepFailed(
                InstallStepFailed::STEP_CONFIG_WRITE,
                'Writing configuration failed: ' . $e->getMessage(),
                true,
                $e,
            );
        }

        $state['config_written'] = true;
        $state['config_path'] = $configPath;
        $state['last_failed_step'] = null;
        $state['last_error'] = null;
        $this->journal->write($state);

        return new InstallResult(
            adminUserId: $adminUserId,
            mfaEnrollmentPromptRequired: true,
            configFilePath: $configPath,
            migrationsApplied: $migrationsApplied,
            resumed: $resumed,
        );
    }

    private function writeConfigFile(DatabaseInstallConfig $db, string $appKey): string
    {
        if (!is_dir($this->configDir)) {
            throw new RuntimeException('Configuration directory does not exist.');
        }

        $config = [
            'app_key' => $appKey,
            'admin_mfa_required' => true,
            'database' => [
                'driver' => $db->driver,
                'host' => $db->host,
                'port' => $db->port,
                'database' => $db->database,
                'username' => $db->username,
                'password' => $db->password,
                'charset' => $db->charset,
            ],
        ];

        $content = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n";
        $target = rtrim($this->configDir, '/' . chr(92)) . '/app.php';
        $tmp = $target . '.tmp.' . bin2hex(random_bytes(4));

        if (file_put_contents($tmp, $content) === false) {
            throw new RuntimeException('Unable to write temporary configuration file.');
        }

        @chmod($tmp, 0600);

        if (!rename($tmp, $target)) {
            @unlink($tmp);

            throw new RuntimeException('Unable to atomically install configuration file.');
        }

        @chmod($target, 0600);

        return $target;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function recordFailure(array $state, string $step, string $error): void
    {
        $state['last_failed_step'] = $step;
        $state['last_error'] = $error;
        $this->journal->write($state);
    }
}
