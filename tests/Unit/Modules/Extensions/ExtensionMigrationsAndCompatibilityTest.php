<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Extensions;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Connection;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Database\TransactionManager;
use QuestionAnswer\Contracts\Extension\ExtensionManifest;
use QuestionAnswer\Modules\Extensions\ExtensionMigrationLedger;
use QuestionAnswer\Modules\Extensions\ExtensionMigrationManager;
use QuestionAnswer\Modules\Extensions\ExtensionMigrationPolicy;
use QuestionAnswer\Modules\Extensions\LifecycleRejected;
use QuestionAnswer\Modules\Extensions\ManifestRejected;
use QuestionAnswer\Modules\Extensions\NamespacedExtensionMigration;

#[CoversClass(ExtensionMigrationManager::class)]
#[CoversClass(NamespacedExtensionMigration::class)]
#[CoversClass(ExtensionMigrationPolicy::class)]
final class ExtensionMigrationsAndCompatibilityTest extends TestCase
{
    /**
     * @param list<string> $capabilities
     */
    private function manifest(
        string $id,
        string $core = '^0.4',
        string $php = '~8.5.0',
        array $capabilities = [],
        string $type = 'plugin',
    ): ExtensionManifest {
        return new ExtensionManifest(
            id: $id,
            name: 'Extension ' . $id,
            version: '1.0.0',
            type: $type,
            coreConstraint: $core,
            phpConstraint: $php,
            license: 'Apache-2.0',
            entrypoint: $type === 'languages' ? null : 'Acme\\Ext\\Module',
            capabilities: $capabilities,
        );
    }

    /**
     * @param list<string> $executedLog
     */
    private function makeMigration(string $version, array &$executedLog, bool $reversible = true): Migration
    {
        return new class ($version, $executedLog, $reversible) implements Migration {
            /**
             * @param list<string> $executedLog
             */
            public function __construct(
                private readonly string $version,
                private array &$executedLog,
                private readonly bool $reversible,
            ) {
            }

            public function version(): string
            {
                return $this->version;
            }

            public function description(): string
            {
                return 'Migration ' . $this->version;
            }

            public function isReversible(): bool
            {
                return $this->reversible;
            }

            public function up(Connection $connection): void
            {
                $this->executedLog[] = 'up:' . $this->version;
            }

            public function down(Connection $connection): void
            {
                $this->executedLog[] = 'down:' . $this->version;
            }
        };
    }

    private function makeConnection(): Connection
    {
        return new class () implements Connection {
            public function fetchOne(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        };
    }

    private function makeTransactions(): TransactionManager
    {
        return new class () implements TransactionManager {
            public function run(callable $callback): mixed
            {
                return $callback();
            }

            public function nestingLevel(): int
            {
                return 0;
            }
        };
    }

    private function makeLedger(): ExtensionMigrationLedger
    {
        return new class () implements ExtensionMigrationLedger {
            /** @var array<string, list<string>> */
            private array $applied = [];

            public function appliedVersions(string $extensionId): array
            {
                return $this->applied[$extensionId] ?? [];
            }

            public function recordApplied(string $extensionId, string $namespacedVersion): void
            {
                $this->applied[$extensionId][] = $namespacedVersion;
            }

            public function recordRolledBack(string $extensionId, string $namespacedVersion): void
            {
                $this->applied[$extensionId] = array_values(array_filter(
                    $this->applied[$extensionId] ?? [],
                    static fn (string $v): bool => $v !== $namespacedVersion
                ));
            }
        };
    }

    public function testNamespacesMigrationsByExtensionIdAndRollsBackOnUninstallWhenDeclared(): void
    {
        $log = [];
        $ledger = $this->makeLedger();
        $manager = new ExtensionMigrationManager($this->makeConnection(), $this->makeTransactions(), $ledger);

        $manifestA = $this->manifest('acme/analytics', capabilities: [ExtensionMigrationPolicy::CAPABILITY_ROLLBACK]);
        $manifestB = $this->manifest('acme/badges', capabilities: [ExtensionMigrationPolicy::CAPABILITY_KEEP]);

        $m1 = $this->makeMigration('0001', $log);
        $m2 = $this->makeMigration('0002', $log);
        $mb1 = $this->makeMigration('0001', $log);

        $appliedA = $manager->migrateForInstall($manifestA, [$m1, $m2], '0.4.0', '8.5.13', 'admin-1');
        $appliedB = $manager->migrateForInstall($manifestB, [$mb1], '0.4.0', '8.5.13', 'admin-1');

        self::assertSame(['ext:acme/analytics:0001', 'ext:acme/analytics:0002'], $appliedA);
        self::assertSame(['ext:acme/badges:0001'], $appliedB);

        // Idempotent re-run applies nothing new.
        self::assertSame([], $manager->migrateForInstall($manifestA, [$m1, $m2], '0.4.0', '8.5.13', 'admin-1'));

        // Uninstall with rollback policy reverses order (0002 then 0001) and clears ledger.
        $uninstallA = $manager->handleUninstall($manifestA, [$m1, $m2], 'admin-1');
        self::assertSame(ExtensionMigrationPolicy::POLICY_ROLLBACK, $uninstallA['policy']);
        self::assertSame(['ext:acme/analytics:0002', 'ext:acme/analytics:0001'], $uninstallA['rolledBack']);
        self::assertSame([], $ledger->appliedVersions('acme/analytics'));
        self::assertSame(['up:0001', 'up:0002', 'up:0001', 'down:0002', 'down:0001'], $log);

        // Uninstall with keep policy preserves applied migrations without running down().
        $uninstallB = $manager->handleUninstall($manifestB, [$mb1], 'admin-1');
        self::assertSame(ExtensionMigrationPolicy::POLICY_KEEP, $uninstallB['policy']);
        self::assertSame([], $uninstallB['rolledBack']);
        self::assertSame(['ext:acme/badges:0001'], $uninstallB['kept']);
        self::assertSame(['ext:acme/badges:0001'], $ledger->appliedVersions('acme/badges'));
    }

    public function testRefusesIncompatibleCoreAndPhpBeforeRunningAnyMigration(): void
    {
        $log = [];
        $manager = new ExtensionMigrationManager($this->makeConnection(), $this->makeTransactions(), $this->makeLedger());
        $m1 = $this->makeMigration('0001', $log);

        try {
            $manager->migrateForInstall($this->manifest('acme/future', core: '>=1.0.0'), [$m1], '0.4.0', '8.5.13');
            self::fail('Expected incompatible core refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_INCOMPATIBLE_CORE, $e->reasonCode);
        }

        try {
            $manager->migrateForInstall($this->manifest('acme/php9', php: '>=9.0.0'), [$m1], '0.4.0', '8.5.13');
            self::fail('Expected incompatible PHP refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_INCOMPATIBLE_PHP, $e->reasonCode);
        }

        // Zero migrations executed for incompatible extensions.
        self::assertSame([], $log);
    }

    public function testRefusesIrreversibleRollbackConflictingPolicyAndLanguagePackMigrations(): void
    {
        $log = [];
        $ledger = $this->makeLedger();
        $manager = new ExtensionMigrationManager($this->makeConnection(), $this->makeTransactions(), $ledger);

        // Language pack cannot ship migrations.
        try {
            $manager->migrateForInstall(
                $this->manifest('acme/lang-it', type: 'languages'),
                [$this->makeMigration('0001', $log)],
                '0.4.0',
                '8.5.13'
            );
            self::fail('Expected language pack migration refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_LANGUAGE_PACK_ENTRYPOINT, $e->reasonCode);
        }

        // Conflicting rollback + keep capabilities refused.
        try {
            ExtensionMigrationPolicy::forManifest($this->manifest('acme/conflict', capabilities: [
                ExtensionMigrationPolicy::CAPABILITY_ROLLBACK,
                ExtensionMigrationPolicy::CAPABILITY_KEEP,
            ]));
            self::fail('Expected conflicting policy refusal.');
        } catch (ManifestRejected $e) {
            self::assertSame(ManifestRejected::REASON_SCHEMA_VIOLATION, $e->reasonCode);
        }

        // Irreversible migration fails closed on rollback uninstall (SEC-G-06).
        $manifest = $this->manifest('acme/irrev', capabilities: [ExtensionMigrationPolicy::CAPABILITY_ROLLBACK]);
        $irreversible = $this->makeMigration('0001', $log, reversible: false);
        $manager->migrateForInstall($manifest, [$irreversible], '0.4.0', '8.5.13');

        try {
            $manager->handleUninstall($manifest, [$irreversible]);
            self::fail('Expected irreversible rollback refusal.');
        } catch (LifecycleRejected $e) {
            self::assertSame(LifecycleRejected::REASON_RECOMPILE_FAILED, $e->reasonCode);
        }

        self::assertSame(['up:0001'], $log);
    }
}
