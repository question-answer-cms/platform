<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Integration\Database;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Database\Migration;
use QuestionAnswer\Core\Database\MigrationLock;
use QuestionAnswer\Core\Database\MigrationRunner;
use QuestionAnswer\Core\Database\PdoConnection;
use QuestionAnswer\Core\Database\PdoTransactionManager;
use QuestionAnswer\Core\Security\DatabaseMfaCredentialStore;
use QuestionAnswer\Core\Security\MfaService;
use QuestionAnswer\Core\Security\Totp;
use QuestionAnswer\Tests\Support\Security\FakeSecretBox;
use QuestionAnswer\Tests\Support\Security\TotpCode;

/**
 * The MFA store against a real server.
 *
 * The replay floor and recovery-code consumption are conditional updates; this proves the SQL
 * actually loses the race the way the service assumes, which an in-memory double cannot.
 *
 * Requires `QA_DB_DSN`; see `SchemaTest` for the container command.
 */
#[Group('database')]
final class DatabaseMfaCredentialStoreTest extends TestCase
{
    private PdoConnection $connection;

    private DatabaseMfaCredentialStore $store;

    private MfaService $mfa;

    protected function setUp(): void
    {
        $dsn = getenv('QA_DB_DSN');

        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('Set QA_DB_DSN (and QA_DB_USER / QA_DB_PASSWORD) to run MFA tests against a server.');
        }

        $pdo = new PDO($dsn, (string) getenv('QA_DB_USER'), (string) getenv('QA_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $this->connection = new PdoConnection($pdo);

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');

        foreach ($tables === false ? [] : $tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (is_string($table)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $table) . '`');
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        /** @var list<class-string<Migration>> $classes */
        $classes = require dirname(__DIR__, 3) . '/database/migrations.php';

        (new MigrationRunner(
            $this->connection,
            new PdoTransactionManager($pdo),
            new MigrationLock($pdo),
        ))->up(array_map(static fn (string $class): Migration => new $class(), $classes));

        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (42, 'mfa@example.com', 'MFA User', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->store = new DatabaseMfaCredentialStore($this->connection);
        $this->mfa = new MfaService(new Totp(), $this->store, new FakeSecretBox());
    }

    public function testEnrolmentRoundTripsThroughTheDatabase(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'mfa@example.com');
        $codes = $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], time()));

        self::assertCount(MfaService::RECOVERY_CODE_COUNT, $codes);
        self::assertTrue($this->mfa->isEnrolled('42'));
        self::assertSame(10, $this->mfa->unusedRecoveryCodeCount('42'));
    }

    public function testTheSeedIsNotStoredInPlaintext(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'mfa@example.com');

        $row = $this->connection->fetchOne('SELECT secret_envelope FROM mfa_credentials WHERE user_id = 42');

        self::assertNotNull($row);
        self::assertStringNotContainsString($enrolment['secret'], (string) $row['secret_envelope']);
    }

    public function testTheReplayFloorOnlyMovesForward(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'mfa@example.com');
        $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], time()));

        $credential = $this->store->credential('42');

        self::assertNotNull($credential);

        $step = $credential['lastStep'];

        self::assertFalse($this->store->advanceStep('42', $step), 'the same step must lose');
        self::assertTrue($this->store->advanceStep('42', $step + 1));
    }

    public function testARecoveryCodeIsConsumedOnceEvenAcrossCalls(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'mfa@example.com');
        $codes = $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], time()));

        self::assertTrue($this->mfa->verifyRecoveryCode('42', $codes[3]));
        self::assertFalse($this->mfa->verifyRecoveryCode('42', $codes[3]));
        self::assertSame(9, $this->mfa->unusedRecoveryCodeCount('42'));
    }

    public function testAnEnvelopeBoundToAnotherUserCannotBeOpened(): void
    {
        $this->connection->execute(
            "INSERT INTO users (id, email, display_name, status, locale, created_at, updated_at) "
            . "VALUES (43, 'other@example.com', 'Other', 'active', 'en', NOW(6), NOW(6))"
        );

        $this->mfa->beginEnrolment('42', 'mfa@example.com');

        $row = $this->connection->fetchOne('SELECT secret_envelope FROM mfa_credentials WHERE user_id = 42');

        self::assertNotNull($row);

        // Copy the envelope into another account: the associated data no longer matches.
        $this->connection->execute(
            'INSERT INTO mfa_credentials (user_id, secret_envelope, last_used_time_step, confirmed_at, created_at, updated_at) '
            . 'VALUES (43, ?, 0, NULL, NOW(6), NOW(6))',
            [(string) $row['secret_envelope']]
        );

        self::assertFalse($this->mfa->verifyCode('43', '123456'));
    }
}
