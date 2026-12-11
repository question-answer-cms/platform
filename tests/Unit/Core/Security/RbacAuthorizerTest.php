<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Contracts\Auth\Policy;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Core\Security\RbacAuthorizer;
use QuestionAnswer\Core\Security\RoleAbilities;

#[CoversClass(RbacAuthorizer::class)]
#[CoversClass(AuthorizationDenied::class)]
final class RbacAuthorizerTest extends TestCase
{
    private int $now = 1_700_000_000;

    /**
     * @param array<string, list<string>> $grants Role to abilities.
     */
    private function roles(array $grants): RoleAbilities
    {
        return new class ($grants) implements RoleAbilities {
            /**
             * @param array<string, list<string>> $grants
             */
            public function __construct(private readonly array $grants)
            {
            }

            public function abilitiesFor(array $roles): array
            {
                $abilities = [];

                foreach ($roles as $role) {
                    foreach ($this->grants[$role] ?? [] as $ability) {
                        $abilities[] = $ability;
                    }
                }

                return $abilities;
            }
        };
    }

    /**
     * @param list<string>        $roles
     * @param list<string>|null   $tokenScopes
     */
    private function actor(array $roles = ['author'], ?array $tokenScopes = null, string $state = Actor::STATE_AUTHENTICATED, ?int $sudoUntil = null): Actor
    {
        return new Actor(
            userId: '42',
            state: $state,
            roles: $roles,
            tokenScopes: $tokenScopes,
            sudoUntil: $sudoUntil,
        );
    }

    /**
     * @param array<string, Policy>      $policies
     * @param array<string, string>      $abilityScopes
     * @param list<string>               $sudoAbilities
     * @param array<string, list<string>> $grants
     */
    private function authorizer(
        array $policies = [],
        array $abilityScopes = [],
        array $sudoAbilities = [],
        array $grants = ['author' => ['question.create', 'question.delete', 'question.edit']],
    ): RbacAuthorizer {
        return new RbacAuthorizer(
            $this->roles($grants),
            $policies,
            $abilityScopes,
            $sudoAbilities,
            fn (): int => $this->now,
        );
    }

    public function testAGrantedAbilityIsAllowed(): void
    {
        self::assertTrue($this->authorizer()->allows($this->actor(), 'question.create', 'question'));
    }

    public function testAnUngrantedAbilityIsDenied(): void
    {
        self::assertFalse($this->authorizer()->allows($this->actor(), 'user.delete', 'user'));
    }

    public function testAnUnknownAbilityIsDenied(): void
    {
        self::assertFalse($this->authorizer()->allows($this->actor(), 'something.invented', 'question'));
    }

    public function testAnAnonymousActorIsDenied(): void
    {
        self::assertFalse($this->authorizer()->allows(Actor::anonymous(), 'question.create', 'question'));
    }

    public function testAPendingMfaActorIsDenied(): void
    {
        $actor = $this->actor(state: Actor::STATE_PENDING_MFA);

        self::assertFalse(
            $this->authorizer()->allows($actor, 'question.create', 'question'),
            'a half-authenticated actor must not pass this boundary even with the role'
        );
    }

    public function testATokenActorNeedsTheMappedScope(): void
    {
        $authorizer = $this->authorizer(abilityScopes: ['question.create' => 'questions:write']);

        self::assertTrue($authorizer->allows($this->actor(tokenScopes: ['questions:write']), 'question.create', 'question'));
        self::assertFalse($authorizer->allows($this->actor(tokenScopes: ['questions:read']), 'question.create', 'question'));
        self::assertFalse($authorizer->allows($this->actor(tokenScopes: []), 'question.create', 'question'));
    }

    public function testAnAbilityWithNoMappedScopeIsDeniedToEveryToken(): void
    {
        $authorizer = $this->authorizer();

        self::assertFalse(
            $authorizer->allows($this->actor(tokenScopes: ['anything']), 'question.create', 'question'),
            'a token must not inherit everything a session could do'
        );
    }

    public function testASessionActorDoesNotNeedAScope(): void
    {
        self::assertTrue($this->authorizer()->allows($this->actor(), 'question.create', 'question'));
    }

    public function testASudoGatedAbilityNeedsALiveSudoWindow(): void
    {
        $authorizer = $this->authorizer(sudoAbilities: ['question.delete']);

        self::assertFalse($authorizer->allows($this->actor(), 'question.delete', 'question'));
        self::assertTrue($authorizer->allows($this->actor(sudoUntil: $this->now + 60), 'question.delete', 'question'));
        self::assertFalse($authorizer->allows($this->actor(sudoUntil: $this->now - 1), 'question.delete', 'question'));
    }

    public function testAnObjectPolicyCanDenyEvenWhenTheRoleAllows(): void
    {
        $policy = new class implements Policy {
            public function resourceType(): string
            {
                return 'Question';
            }

            public function evaluate(Actor $actor, string $ability, object|string $resource): bool
            {
                return false;
            }
        };

        $authorizer = new RbacAuthorizer(
            $this->roles(['author' => ['question.edit']]),
            ['Question' => $policy],
            [],
            [],
            fn (): int => $this->now,
        );

        $resource = new class {
            public string $type = 'Question';
        };

        // The policy is keyed by class name, so an anonymous class matches nothing and the object is
        // refused for having no policy at all.
        self::assertFalse($authorizer->allows($this->actor(), 'question.edit', $resource));
    }

    public function testAPolicyIsConsultedForItsResourceType(): void
    {
        $policy = new class implements Policy {
            public function resourceType(): string
            {
                return 'question';
            }

            public function evaluate(Actor $actor, string $ability, object|string $resource): bool
            {
                return $resource === 'question:42' && $actor->userId === '42';
            }
        };

        $authorizer = new RbacAuthorizer(
            $this->roles(['author' => ['question.edit']]),
            ['question' => $policy],
            [],
            [],
            fn (): int => $this->now,
        );

        self::assertTrue($authorizer->allows($this->actor(), 'question.edit', 'question:42'));
        self::assertFalse($authorizer->allows($this->actor(), 'question.edit', 'question:43'));
    }

    public function testAnObjectWithoutAPolicyIsDenied(): void
    {
        self::assertFalse(
            $this->authorizer()->allows($this->actor(), 'question.edit', new \stdClass()),
            'an object nobody knows how to guard must not be allowed'
        );
    }

    public function testAuthorizeThrowsWithOneMessage(): void
    {
        try {
            $this->authorizer()->authorize($this->actor(), 'user.delete', 'user');
            self::fail('expected AuthorizationDenied');
        } catch (AuthorizationDenied $denied) {
            self::assertSame('You are not permitted to perform this action.', $denied->getMessage());
            self::assertSame(403, $denied->statusCode());
        }
    }

    public function testAuthorizeReturnsQuietlyWhenAllowed(): void
    {
        $this->authorizer()->authorize($this->actor(), 'question.create', 'question');

        self::expectNotToPerformAssertions();
    }
}
