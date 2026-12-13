<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Logging\SecretRedactor;
use QuestionAnswer\Core\Security\AuditActions;
use QuestionAnswer\Core\Security\AuditingAuthorizer;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Core\Security\DatabaseAuditLogger;
use QuestionAnswer\Core\Security\RbacAuthorizer;
use QuestionAnswer\Core\Security\RoleAbilities;
use QuestionAnswer\Core\Security\SecurityAudit;

/**
 * The audit trail against a real server, driven by the abuse cases SEC-009 names.
 *
 * Each scenario is an attack that a security control is supposed to stop; the test asserts the control
 * stopped it **and** that the attempt was recorded, because an attack nobody can see afterwards is
 * almost as bad as one that succeeded. It also scans every stored row for the secrets the scenario
 * submitted.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class AuditTrailTest extends TestCase
{
    private const SECRET_PASSWORD = 'correct-horse-battery-staple';

    private const SECRET_TOKEN = 'tok_live_this_is_a_placeholder';

    private PDO $pdo;

    private PdoConnection $connection;

    private DatabaseAuditLogger $audit;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run audit tests against a server.');
        }

        $this->pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($this->pdo);

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');

        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (is_string($table)) {
                $this->pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        (new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($this->pdo),
            new MigrationLock($this->pdo),
        ))->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'admin@example.com', 'Admin', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->audit = new DatabaseAuditLogger(
            $this->connection,
            new SecretRedactor(),
            ipHashKey: 'test-pepper',
            requestId: 'req-0123456789abcdef',
            clientIp: '203.0.113.9',
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->connection->fetchAll('SELECT * FROM audit_events ORDER BY id');
    }

    public function testAnEventIsAppendOnlyAndCarriesItsDetails(): void
    {
        $this->audit->record(AuditActions::LOGIN_SUCCEEDED, '42', 'user', '42', 'success', ['method' => 'password']);

        $rows = $this->rows();

        self::assertCount(1, $rows);
        self::assertSame(AuditActions::LOGIN_SUCCEEDED, $rows[0]['action']);

        /** @var array{outcome: string, metadata: array<string, mixed>} $details */
        $details = json_decode((string) $rows[0]['details'], true);

        self::assertSame('success', $details['outcome']);
        self::assertSame('password', $details['metadata']['method']);
    }

    public function testTheRowIsWrittenWithTheRequestAndAKeyedAddressHash(): void
    {
        $this->audit->record(AuditActions::LOGOUT, '42', 'user', '42');

        $row = $this->rows()[0];

        self::assertSame('req-0123456789abcdef', $row['request_id']);
        self::assertSame(
            hash_hmac('sha256', '203.0.113.9', 'test-pepper', true),
            $row['ip_hash'],
            'the address is stored as a keyed hash, not as an address'
        );
    }

    public function testSecretsInMetadataAreRedactedBeforeStorage(): void
    {
        $this->audit->record(AuditActions::SETTINGS_CHANGED, '42', 'settings', 'global', 'success', [
            'password' => self::SECRET_PASSWORD,
            'api_token' => self::SECRET_TOKEN,
            'cookie' => 'qa_session=abc123',
            'csrf_token' => 'csrf-abc',
            'smtp_host' => 'smtp.example.com',
        ]);

        $stored = (string) $this->rows()[0]['details'];

        self::assertStringContainsString(SecretRedactor::PLACEHOLDER, $stored);
        self::assertStringNotContainsString(self::SECRET_PASSWORD, $stored);
        self::assertStringNotContainsString(self::SECRET_TOKEN, $stored);
        self::assertStringNotContainsString('abc123', $stored);
        self::assertStringContainsString('smtp.example.com', $stored, 'non-sensitive values stay readable');
    }

    public function testStructuredMetadataIsNotSerialisedIntoTheRow(): void
    {
        // Deliberately mistyped: PHP does not enforce the contract's scalar requirement at runtime,
        // and the writer must drop a structured value rather than serialise it.
        /** @var array<string, mixed> $structured */
        $structured = ['nested' => ['token' => 'nested-secret-value']];

        $this->audit->record(AuditActions::SETTINGS_CHANGED, '42', 'settings', 'global', 'success', $structured);

        $stored = (string) $this->rows()[0]['details'];

        self::assertStringNotContainsString('nested-secret-value', $stored);
        self::assertStringContainsString('[omitted]', $stored);
    }

    public function testTheWriterExposesNoWayToRewriteHistory(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $method): string => strtolower($method->getName()),
            (new \ReflectionClass(DatabaseAuditLogger::class))->getMethods(\ReflectionMethod::IS_PUBLIC)
        );

        foreach (['update', 'delete', 'remove', 'truncate', 'purge', 'edit'] as $forbidden) {
            self::assertNotContains($forbidden, $methods, 'an audit writer must not expose ' . $forbidden);
        }
    }

    /**
     * Abuse case: credential stuffing — many failed logins from one source.
     */
    public function testCredentialStuffingLeavesRowsAndNoAddresses(): void
    {
        $audit = new SecurityAudit($this->audit);

        for ($i = 0; $i < 5; $i++) {
            $audit->loginFailed('victim' . $i . '@example.com');
        }

        $rows = $this->rows();

        self::assertCount(5, $rows);

        foreach ($rows as $row) {
            self::assertSame(AuditActions::LOGIN_FAILED, $row['action']);
            self::assertSame('failure', json_decode((string) $row['details'], true)['outcome']);
            self::assertStringNotContainsString('victim', (string) $row['details']);
        }
    }

    /**
     * Abuse case: an authenticated user attempts an action their role does not grant.
     */
    public function testAPrivilegeEscalationAttemptIsDeniedAndRecorded(): void
    {
        $roles = new class implements RoleAbilities {
            public function abilitiesFor(array $roles): array
            {
                return ['question.create'];
            }
        };

        $authorizer = new AuditingAuthorizer(
            new RbacAuthorizer($roles, [], [], [], static fn (): int => 1_700_000_000),
            $this->audit,
        );

        $actor = new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['author']);

        self::assertFalse($authorizer->allows($actor, 'user.delete', 'user'));

        $rows = $this->rows();

        self::assertCount(1, $rows);
        self::assertSame(AuditActions::AUTHORIZATION_DENIED, $rows[0]['action']);
        self::assertSame(42, (int) $rows[0]['actor_id']);
        self::assertSame('denied', json_decode((string) $rows[0]['details'], true)['outcome']);
    }

    /**
     * Abuse case: an authorization denial is re-thrown unchanged, so the caller cannot tell that an
     * audit write happened, and the row is not written twice.
     */
    public function testADenialIsRecordedOnceEvenThroughAuthorize(): void
    {
        $roles = new class implements RoleAbilities {
            public function abilitiesFor(array $roles): array
            {
                return [];
            }
        };

        $authorizer = new AuditingAuthorizer(
            new RbacAuthorizer($roles, [], [], [], static fn (): int => 1_700_000_000),
            $this->audit,
        );

        try {
            $authorizer->authorize(new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED), 'user.delete', 'user');
            self::fail('expected denial');
        } catch (AuthorizationDenied) {
            self::assertCount(1, $this->rows());
        }
    }

    /**
     * Abuse case: MFA brute force — repeated failures are recorded, and the password never is.
     */
    public function testMfaFailuresAreRecordedWithoutSecrets(): void
    {
        $audit = new SecurityAudit($this->audit);

        for ($i = 0; $i < 3; $i++) {
            $audit->mfaFailed('42');
        }

        $audit->mfaSucceeded('42');

        $rows = $this->rows();

        self::assertCount(4, $rows);

        // Ids are random, so the rows are grouped by action rather than by position.
        $actions = array_map(static fn (array $row): string => (string) $row['action'], $rows);

        self::assertSame(3, count(array_keys($actions, AuditActions::MFA_FAILED, true)));
        self::assertSame(1, count(array_keys($actions, AuditActions::MFA_SUCCEEDED, true)));

        foreach ($rows as $row) {
            self::assertStringNotContainsString(self::SECRET_PASSWORD, (string) $row['details']);
            self::assertStringNotContainsString(self::SECRET_TOKEN, (string) $row['details']);
        }
    }

    /**
     * Abuse case: an administrative permission change — the row names the actor, the target and the
     * resulting roles.
     */
    public function testAPermissionChangeIsRecordedWithActorAndRoles(): void
    {
        (new SecurityAudit($this->audit))->permissionChanged('42', '43', ['admin']);

        $rows = $this->rows();
        $details = json_decode((string) $rows[0]['details'], true);

        self::assertSame(AuditActions::PERMISSION_CHANGED, $rows[0]['action']);
        self::assertSame(42, (int) $rows[0]['actor_id']);
        self::assertSame(43, (int) $rows[0]['target_id']);
        self::assertSame('admin', $details['metadata']['roles']);
    }

    public function testAnInvalidActionNameIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->audit->record('Not An Action', '42', 'user', '42');
    }

    public function testTheAuditLoggerIsUsableThroughItsContract(): void
    {
        self::assertInstanceOf(AuditLogger::class, $this->audit);
    }
}
