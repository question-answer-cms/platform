<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Security\AuditLogger;
use QuestionAnswer\Contracts\Auth\Authorizer;
use QuestionAnswer\Core\Security\AuditActions;
use QuestionAnswer\Core\Security\AuditingAuthorizer;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Core\Security\SecurityAudit;

#[CoversClass(AuditingAuthorizer::class)]
#[CoversClass(SecurityAudit::class)]
#[CoversClass(AuditActions::class)]
final class AuditTest extends TestCase
{
    /**
     * @var list<array{action: string, actor: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, mixed>}>
     */
    private array $rows = [];

    private function audit(): AuditLogger
    {
        return new class ($this->rows) implements AuditLogger {
            /**
             * @param list<array{action: string, actor: ?string, targetType: string, targetId: string, outcome: string, metadata: array<string, mixed>}> $rows
             */
            public function __construct(private array &$rows)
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
                $this->rows[] = [
                    'action' => $action,
                    'actor' => $actorUserId,
                    'targetType' => $targetType,
                    'targetId' => $targetId,
                    'outcome' => $outcome,
                    'metadata' => $metadata,
                ];
            }
        };
    }

    private function actor(): Actor
    {
        return new Actor(userId: '42', state: Actor::STATE_AUTHENTICATED, roles: ['author']);
    }

    public function testADenialIsRecordedWithoutChangingTheDecision(): void
    {
        $authorizer = new AuditingAuthorizer(
            new class implements Authorizer {
                public function allows(Actor $actor, string $ability, object|string $resource): bool
                {
                    return false;
                }

                public function authorize(Actor $actor, string $ability, object|string $resource): void
                {
                    throw AuthorizationDenied::forAbility($ability);
                }
            },
            $this->audit(),
        );

        self::assertFalse($authorizer->allows($this->actor(), 'question.delete', 'question'));
        self::assertCount(1, $this->rows);
        self::assertSame(AuditActions::AUTHORIZATION_DENIED, $this->rows[0]['action']);
        self::assertSame('denied', $this->rows[0]['outcome']);
        self::assertSame('question.delete', $this->rows[0]['metadata']['ability']);
    }

    public function testAnAuthorizeDenialIsRethrownAndRecordedOnce(): void
    {
        $authorizer = new AuditingAuthorizer(
            new class implements Authorizer {
                public function allows(Actor $actor, string $ability, object|string $resource): bool
                {
                    return false;
                }

                public function authorize(Actor $actor, string $ability, object|string $resource): void
                {
                    throw AuthorizationDenied::forAbility($ability);
                }
            },
            $this->audit(),
        );

        try {
            $authorizer->authorize($this->actor(), 'user.delete', 'user');
            self::fail('expected denial');
        } catch (AuthorizationDenied) {
            self::assertCount(1, $this->rows, 'the decorator must not double-record');
        }
    }

    public function testAnAllowedRequestWritesNothing(): void
    {
        $authorizer = new AuditingAuthorizer(
            new class implements Authorizer {
                public function allows(Actor $actor, string $ability, object|string $resource): bool
                {
                    return true;
                }

                public function authorize(Actor $actor, string $ability, object|string $resource): void
                {
                }
            },
            $this->audit(),
        );

        self::assertTrue($authorizer->allows($this->actor(), 'question.create', 'question'));
        self::assertSame([], $this->rows);
    }

    public function testAFailedLoginRecordsADigestNotTheIdentifier(): void
    {
        (new SecurityAudit($this->audit()))->loginFailed('alice@example.com');

        $metadata = $this->rows[0]['metadata'];

        self::assertSame(AuditActions::LOGIN_FAILED, $this->rows[0]['action']);
        self::assertSame(hash('sha256', 'alice@example.com'), $metadata['identifier_hash']);
        self::assertStringNotContainsString('alice', json_encode($metadata) ?: '');
    }

    public function testAPermissionChangeRecordsTheRoles(): void
    {
        (new SecurityAudit($this->audit()))->permissionChanged('1', '42', ['admin', 'moderator']);

        self::assertSame(AuditActions::PERMISSION_CHANGED, $this->rows[0]['action']);
        self::assertSame('1', $this->rows[0]['actor']);
        self::assertSame('42', $this->rows[0]['targetId']);
        self::assertSame('admin,moderator', $this->rows[0]['metadata']['roles']);
    }

    public function testActionNamesAreLowercaseDottedIdentifiers(): void
    {
        foreach (AuditActions::ALL as $action) {
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_.]*$/', $action, $action);
        }
    }

    public function testEveryActionIsUnique(): void
    {
        self::assertSame(count(AuditActions::ALL), count(array_unique(AuditActions::ALL)));
    }
}
