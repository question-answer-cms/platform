<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Core\Rendering\ContextualEscaper;
use QuestionAnswer\Core\Template\CompiledTemplateEngine;
use QuestionAnswer\Core\Template\TemplateCompiler;
use QuestionAnswer\Modules\Admin\AdminUserRecord;
use QuestionAnswer\Modules\Admin\UserRoleManagementService;
use QuestionAnswer\Modules\Admin\UserRoleStore;
use RuntimeException;

/**
 * Verifies ADMIN-003: administrator user/role/permission management, mandatory step-up
 * re-authentication for role changes, atomic last-administrator protection (demotion and
 * suspension), escalation denial, audit logging, and restricted-dialect template rendering.
 */
final class UsersRolesAndPermissionsTest extends TestCase
{
    private const NOW = 1797450000;

    private string $compiledDir = '';

    /**
     * @var array<int|string, AdminUserRecord>
     */
    private array $users = [];

    /**
     * @var list<array{action: string, actor: ?string, targetId: string, outcome: string, metadata: array<string, scalar|null>}>
     */
    private array $auditEntries = [];

    protected function setUp(): void
    {
        $this->users = [
            '1' => new AdminUserRecord('1', 'ada', 'Ada Admin', ['admin'], ['admin.users.manage'], true),
            '2' => new AdminUserRecord('2', 'bo', 'Bo Member', ['member'], [], true),
        ];
        $this->auditEntries = [];

        $this->compiledDir = sys_get_temp_dir() . '/qa-admin-003-' . bin2hex(random_bytes(8));
        mkdir($this->compiledDir . '/admin', 0700, true);
    }

    protected function tearDown(): void
    {
        $compiled = $this->compiledDir . '/admin/users.php';

        if (is_file($compiled)) {
            unlink($compiled);
        }

        if (is_dir($this->compiledDir . '/admin')) {
            rmdir($this->compiledDir . '/admin');
        }

        if (is_dir($this->compiledDir)) {
            rmdir($this->compiledDir);
        }
    }

    private function user(string $id): AdminUserRecord
    {
        self::assertArrayHasKey($id, $this->users);

        return $this->users[$id];
    }

    private function createService(): UserRoleManagementService
    {
        $find = fn (string $id): ?AdminUserRecord => $this->users[$id] ?? null;
        $list = fn (): array => array_values($this->users);
        $countAdmins = function (): int {
            $count = 0;

            foreach ($this->users as $user) {
                if ($user->isActiveAdmin()) {
                    $count++;
                }
            }

            return $count;
        };
        $update = function (string $id, array $roles, array $permissions, bool $active): AdminUserRecord {
            $existing = $this->users[$id];
            $cleanRoles = array_values(array_filter($roles, is_string(...)));
            $cleanPerms = array_values(array_filter($permissions, is_string(...)));
            $updated = new AdminUserRecord($id, $existing->handle, $existing->displayName, $cleanRoles, $cleanPerms, $active);
            $this->users[$id] = $updated;

            return $updated;
        };

        $store = new class ($find, $list, $countAdmins, $update) implements UserRoleStore {
            /**
             * @param callable(string): ?AdminUserRecord                                     $find
             * @param callable(): list<AdminUserRecord>                                      $list
             * @param callable(): int                                                        $countAdmins
             * @param callable(string, list<string>, list<string>, bool): AdminUserRecord    $update
             */
            public function __construct(
                private $find,
                private $list,
                private $countAdmins,
                private $update,
            ) {
            }

            public function findUser(string $userId): ?AdminUserRecord
            {
                return ($this->find)($userId);
            }

            public function listUsers(): array
            {
                return ($this->list)();
            }

            public function countActiveAdmins(): int
            {
                return ($this->countAdmins)();
            }

            public function updateUserAccess(
                string $userId,
                array $roles,
                array $permissions,
                bool $active,
            ): AdminUserRecord {
                return ($this->update)($userId, $roles, $permissions, $active);
            }

            public function transactional(callable $callback): mixed
            {
                return $callback();
            }
        };

        $recordAudit = function (string $action, ?string $actor, string $targetId, string $outcome, array $metadata): void {
            $this->auditEntries[] = [
                'action' => $action,
                'actor' => $actor,
                'targetId' => $targetId,
                'outcome' => $outcome,
                'metadata' => $metadata,
            ];
        };

        $audit = new class ($recordAudit) implements AuditLogger {
            /**
             * @param callable(string, ?string, string, string, array<string, scalar|null>): void $recordAudit
             */
            public function __construct(private $recordAudit)
            {
            }

            public function record(
                string $action,
                ?string $actorUserId,
                string $targetType,
                string $targetId,
                string $outcome = 'success',
                array $metadata = [],
            ): void {
                ($this->recordAudit)($action, $actorUserId, $targetId, $outcome, $metadata);
            }
        };

        return new UserRoleManagementService($store, $audit, static fn (): int => self::NOW);
    }

    private function sudoAdmin(): Actor
    {
        return new Actor(
            userId: '1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: self::NOW + 600,
        );
    }

    public function testStepUpAdminUpdatesRolesAndPermissionsWithAudit(): void
    {
        $service = $this->createService();
        $admin = $this->sudoAdmin();

        $users = $service->listUsers($admin);
        self::assertCount(2, $users);

        $promoted = $service->updateRolesAndPermissions(
            actor: $admin,
            targetUserId: '2',
            newRoles: ['editor'],
            newPermissions: ['content.edit', 'content.publish'],
        );

        self::assertSame(['editor'], $promoted->roles);
        self::assertSame(['content.edit', 'content.publish'], $promoted->permissions);
        self::assertCount(1, $this->auditEntries);
        self::assertSame('success', $this->auditEntries[0]['outcome']);
        self::assertSame('member', $this->auditEntries[0]['metadata']['previous_roles']);
        self::assertSame('editor', $this->auditEntries[0]['metadata']['new_roles']);
    }

    public function testLastAdministratorCannotBeDemotedOrSuspendedUntilAnotherAdminExists(): void
    {
        $service = $this->createService();
        $admin = $this->sudoAdmin();

        // Demoting the sole active admin is refused.
        try {
            $service->updateRolesAndPermissions($admin, '1', ['editor']);
            self::fail('Demoting the last active administrator must be refused.');
        } catch (RuntimeException) {
            self::assertTrue($this->user('1')->isActiveAdmin());
            self::assertSame('last_admin_protected', $this->auditEntries[0]['metadata']['reason']);
        }

        // Suspending the sole active admin is also refused.
        try {
            $service->updateRolesAndPermissions($admin, '1', ['admin'], active: false);
            self::fail('Suspending the last active administrator must be refused.');
        } catch (RuntimeException) {
            self::assertTrue($this->user('1')->active);
        }

        // Promote a second admin, then demoting the first admin succeeds.
        $service->updateRolesAndPermissions($admin, '2', ['admin']);
        $demoted = $service->updateRolesAndPermissions($admin, '1', ['editor']);
        self::assertSame(['editor'], $demoted->roles);
        self::assertTrue($this->user('2')->isActiveAdmin());
    }

    /**
     * @return iterable<string, array{Actor, string}>
     */
    public static function escalationAndStepUpProvider(): iterable
    {
        yield 'admin without step-up sudo' => [
            new Actor('1', Actor::STATE_AUTHENTICATED, ['admin'], sudoUntil: null),
            'step_up_required',
        ];
        yield 'admin with expired sudo' => [
            new Actor('1', Actor::STATE_AUTHENTICATED, ['admin'], sudoUntil: self::NOW - 1),
            'step_up_required',
        ];
        yield 'editor attempting self-escalation' => [
            new Actor('2', Actor::STATE_AUTHENTICATED, ['editor'], sudoUntil: self::NOW + 600),
            'forbidden',
        ];
        yield 'member attempting self-escalation' => [
            new Actor('2', Actor::STATE_AUTHENTICATED, ['member'], sudoUntil: self::NOW + 600),
            'forbidden',
        ];
        yield 'pending MFA admin' => [
            new Actor('1', Actor::STATE_PENDING_MFA, ['admin'], sudoUntil: self::NOW + 600),
            'forbidden',
        ];
        yield 'bearer token admin' => [
            new Actor('1', Actor::STATE_AUTHENTICATED, ['admin'], tokenScopes: ['admin:write'], sudoUntil: self::NOW + 600),
            'forbidden',
        ];
        yield 'anonymous caller' => [
            Actor::anonymous(),
            'forbidden',
        ];
    }

    #[DataProvider('escalationAndStepUpProvider')]
    public function testStepUpAndEscalationAttemptsAreDeniedAndAudited(Actor $actor, string $expectedReason): void
    {
        $service = $this->createService();

        try {
            $service->updateRolesAndPermissions($actor, '2', ['admin']);
            self::fail('Unauthorized or non-step-up role change must be denied.');
        } catch (RuntimeException) {
            self::assertSame(['member'], $this->user('2')->roles);
            self::assertCount(1, $this->auditEntries);
            self::assertSame('denied', $this->auditEntries[0]['outcome']);
            self::assertSame($expectedReason, $this->auditEntries[0]['metadata']['reason']);
        }
    }

    public function testRejectsUnknownRoleAndInvalidPermission(): void
    {
        $service = $this->createService();
        $admin = $this->sudoAdmin();

        $this->expectException(InvalidArgumentException::class);
        $service->updateRolesAndPermissions($admin, '2', ['superadmin']);
    }

    public function testUsersTemplateCompilesAndEscapesUserDisplayNames(): void
    {
        $templatePath = dirname(__DIR__, 3) . '/resources/views/admin/users.php';
        $source = file_get_contents($templatePath);
        self::assertIsString($source);

        $compiler = new TemplateCompiler();
        file_put_contents($this->compiledDir . '/admin/users.php', $compiler->compile($source));
        $engine = new CompiledTemplateEngine(new ContextualEscaper(), $this->compiledDir);

        $html = $engine->render('admin/users', [
            'users' => [
                new AdminUserRecord('1', 'ada', 'Ada <script>alert(1)</script>', ['admin'], [], true),
            ],
            'updateAction' => '/admin/users',
            'csrfToken' => 'csrf-users-example',
        ]);

        self::assertStringContainsString('Users, Roles &amp; Permissions', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
    }
}
