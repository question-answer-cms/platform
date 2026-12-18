<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Installer;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Security\PasswordHasher;
use QuestionAnswer\Modules\Installer\DatabaseAndAdminInstaller;
use QuestionAnswer\Modules\Installer\DatabaseInstallConfig;
use QuestionAnswer\Modules\Installer\FirstAdminInput;
use QuestionAnswer\Modules\Installer\InstallerProvisioner;
use QuestionAnswer\Modules\Installer\InstallStateJournal;
use QuestionAnswer\Modules\Installer\InstallStepFailed;
use RuntimeException;

/**
 * Verifies INS-003: DB connection testing, migrations, first-admin creation under
 * password policy with MFA prompt, app key generation, 0600 config permissions,
 * bad-credential handling, and resumable recovery after mid-install failure.
 */
final class DatabaseAndAdminCreationTest extends TestCase
{
    private string $tempRoot = '';
    private string $storageDir = '';
    private string $configDir = '';

    private int $migrationRuns = 0;
    private int $adminCreations = 0;
    private bool $failOnAdminCreate = false;
    private string $capturedPasswordHash = '';

    protected function setUp(): void
    {
        $this->tempRoot = sys_get_temp_dir() . '/qa-ins-003-' . bin2hex(random_bytes(8));
        $this->storageDir = $this->tempRoot . '/storage';
        $this->configDir = $this->tempRoot . '/config';
        mkdir($this->storageDir, 0700, true);
        mkdir($this->configDir, 0700, true);

        $this->migrationRuns = 0;
        $this->adminCreations = 0;
        $this->failOnAdminCreate = false;
        $this->capturedPasswordHash = '';
    }

    protected function tearDown(): void
    {
        foreach ([$this->storageDir, $this->configDir] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $entries = scandir($dir);

            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    $path = $dir . '/' . $entry;

                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }

            rmdir($dir);
        }

        if (is_dir($this->tempRoot)) {
            rmdir($this->tempRoot);
        }
    }

    private function createInstaller(): DatabaseAndAdminInstaller
    {
        $testConn = static function (DatabaseInstallConfig $db): void {
            if ($db->password !== 'valid-db-pass-0000') {
                throw new RuntimeException('Access denied for user.');
            }
        };

        $runMigrations = function (DatabaseInstallConfig $db): int {
            $this->migrationRuns++;

            return 12;
        };

        $createAdmin = function (
            DatabaseInstallConfig $db,
            string $email,
            string $handle,
            string $displayName,
            string $passwordHash,
        ): string {
            if ($this->failOnAdminCreate) {
                throw new RuntimeException('Transient DB write timeout.');
            }

            $this->adminCreations++;
            $this->capturedPasswordHash = $passwordHash;

            return 'u-admin-1';
        };

        $provisioner = new class ($testConn, $runMigrations, $createAdmin) implements InstallerProvisioner {
            /**
             * @param callable(DatabaseInstallConfig): void $testConn
             * @param callable(DatabaseInstallConfig): int $runMigrations
             * @param callable(DatabaseInstallConfig, string, string, string, string): string $createAdmin
             */
            public function __construct(
                private readonly mixed $testConn,
                private readonly mixed $runMigrations,
                private readonly mixed $createAdmin,
            ) {
            }

            public function testConnection(DatabaseInstallConfig $db): void
            {
                ($this->testConn)($db);
            }

            public function runMigrations(DatabaseInstallConfig $db): int
            {
                return ($this->runMigrations)($db);
            }

            public function createFirstAdmin(
                DatabaseInstallConfig $db,
                string $email,
                string $handle,
                string $displayName,
                string $passwordHash,
            ): string {
                return ($this->createAdmin)($db, $email, $handle, $displayName, $passwordHash);
            }
        };

        $hasher = new class () implements PasswordHasher {
            public function hash(string $plainPassword): string
            {
                return 'hashed:' . hash('sha256', $plainPassword);
            }

            public function verify(string $plainPassword, string $storedHash): bool
            {
                return hash_equals($storedHash, $this->hash($plainPassword));
            }

            public function needsRehash(string $storedHash): bool
            {
                return false;
            }
        };

        return new DatabaseAndAdminInstaller(
            $provisioner,
            $hasher,
            new InstallStateJournal($this->storageDir),
            $this->configDir,
        );
    }

    private function validDb(): DatabaseInstallConfig
    {
        return new DatabaseInstallConfig(
            host: '127.0.0.1',
            port: 3306,
            database: 'qa_cms',
            username: 'qa_user',
            password: 'valid-db-pass-0000',
        );
    }

    private function validAdmin(): FirstAdminInput
    {
        return new FirstAdminInput(
            email: 'ada@qa.example',
            handle: 'ada',
            displayName: 'Ada Admin',
            password: 'Correct-Horse-99!',
        );
    }

    public function testFreshInstallCreatesAdminWithMfaPromptAppKeyAnd0600Config(): void
    {
        $installer = $this->createInstaller();
        $result = $installer->install($this->validDb(), $this->validAdmin());

        self::assertSame('u-admin-1', $result->adminUserId);
        self::assertTrue($result->mfaEnrollmentPromptRequired);
        self::assertSame(12, $result->migrationsApplied);
        self::assertFalse($result->resumed);
        self::assertFileExists($result->configFilePath);

        if (DIRECTORY_SEPARATOR === '/') {
            $perms = fileperms($result->configFilePath);
            self::assertIsInt($perms);
            self::assertSame(0600, $perms & 0777);
        }

        /** @var array<string, mixed> $written */
        $written = require $result->configFilePath;
        self::assertIsString($written['app_key'] ?? null);
        self::assertStringStartsWith('base64:', $written['app_key']);
        self::assertTrue($written['admin_mfa_required'] ?? false);

        // Plaintext admin password must never be stored in config or journal.
        $configRaw = file_get_contents($result->configFilePath);
        self::assertIsString($configRaw);
        self::assertStringNotContainsString('Correct-Horse-99!', $configRaw);
        self::assertStringStartsWith('hashed:', $this->capturedPasswordHash);
    }

    public function testBadCredentialsFailAtDbConnectAndCanResumeWithValidCredentials(): void
    {
        $installer = $this->createInstaller();
        $badDb = new DatabaseInstallConfig('127.0.0.1', 3306, 'qa_cms', 'qa_user', 'wrong-pass');

        try {
            $installer->install($badDb, $this->validAdmin());
            self::fail('Bad DB credentials must fail installation.');
        } catch (InstallStepFailed $e) {
            self::assertSame(InstallStepFailed::STEP_DB_CONNECT, $e->step);
            self::assertTrue($e->resumable);
            self::assertSame(0, $this->migrationRuns);
            self::assertSame(0, $this->adminCreations);
            self::assertFileDoesNotExist($this->configDir . '/app.php');
        }

        // Retrying with valid credentials resumes cleanly and completes.
        $resumed = $installer->install($this->validDb(), $this->validAdmin());
        self::assertTrue($resumed->resumed);
        self::assertSame(1, $this->migrationRuns);
        self::assertSame(1, $this->adminCreations);
        self::assertFileExists($resumed->configFilePath);
    }

    public function testMidInstallFailureLeavesResumableStateWithoutReRunningMigrations(): void
    {
        $installer = $this->createInstaller();
        $this->failOnAdminCreate = true;

        try {
            $installer->install($this->validDb(), $this->validAdmin());
            self::fail('Simulated admin creation failure must throw InstallStepFailed.');
        } catch (InstallStepFailed $e) {
            self::assertSame(InstallStepFailed::STEP_ADMIN_CREATE, $e->step);
            self::assertTrue($e->resumable);
            self::assertSame(1, $this->migrationRuns);
            self::assertSame(0, $this->adminCreations);
        }

        // Resume after fixing transient DB write failure: migrations must NOT re-run.
        $this->failOnAdminCreate = false;
        $resumed = $installer->install($this->validDb(), $this->validAdmin());

        self::assertTrue($resumed->resumed);
        self::assertSame(1, $this->migrationRuns);
        self::assertSame(1, $this->adminCreations);
        self::assertSame('u-admin-1', $resumed->adminUserId);
        self::assertFileExists($resumed->configFilePath);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function weakPasswordProvider(): iterable
    {
        yield 'too short' => ['Short1!'];
        yield 'contains handle' => ['My-ada-Password9!'];
        yield 'contains email' => ['ada@qa.example-99!'];
        yield 'single character class under 16' => ['abcdefghijklm'];
    }

    #[DataProvider('weakPasswordProvider')]
    public function testWeakAdminPasswordIsRejectedByPolicy(string $weakPassword): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FirstAdminInput('ada@qa.example', 'ada', 'Ada Admin', $weakPassword);
    }
}
