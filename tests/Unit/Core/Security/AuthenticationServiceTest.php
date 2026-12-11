<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\Argon2PasswordHasher;
use QuestionAnswer\Core\Security\PasswordPolicy;
use QuestionAnswer\Core\Security\AuthenticationFailed;
use QuestionAnswer\Core\Security\AuthenticationService;
use QuestionAnswer\Core\Security\RegistrationRefused;
use QuestionAnswer\Core\Security\RegistrationService;
use QuestionAnswer\Tests\Support\Users\InMemoryUserAccounts;
use QuestionAnswer\Tests\Support\Users\RecordingPasswordHasher;

#[CoversClass(AuthenticationService::class)]
#[CoversClass(RegistrationService::class)]
#[CoversClass(AuthenticationFailed::class)]
#[CoversClass(RegistrationRefused::class)]
final class AuthenticationServiceTest extends TestCase
{
    private InMemoryUserAccounts $accounts;

    protected function setUp(): void
    {
        $this->accounts = new InMemoryUserAccounts();
    }

    private function seededUser(string $password = 'correct horse battery', string $status = 'active', string $hash = 'legacy-hash'): void
    {
        $this->accounts->seed([
            'id' => '42',
            'email' => 'alice@example.com',
            'display_name' => 'Alice',
            // A distinct stored value, so a rehash is observably different from the original.
            'password_hash' => $hash,
            'status' => $status,
            'locale' => 'en',
        ]);
    }

    public function testASuccessfulLoginReturnsTheUser(): void
    {
        $this->seededUser();
        $hasher = new RecordingPasswordHasher(['correct horse battery' => 'legacy-hash']);

        $user = (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('alice@example.com', 'correct horse battery');

        self::assertSame('42', $user['id']);
        self::assertSame('alice@example.com', $user['email']);
    }

    public function testAWrongPasswordFailsWithTheGenericMessage(): void
    {
        $this->seededUser();
        $hasher = new RecordingPasswordHasher(['correct horse battery' => 'legacy-hash']);

        $this->expectException(AuthenticationFailed::class);
        $this->expectExceptionMessage('The email address or password is incorrect.');

        (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('alice@example.com', 'wrong');
    }

    public function testAnUnknownAddressFailsWithTheSameMessage(): void
    {
        $hasher = new RecordingPasswordHasher();

        try {
            (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('nobody@example.com', 'anything');
            self::fail('expected AuthenticationFailed');
        } catch (AuthenticationFailed $failure) {
            self::assertSame(
                'The email address or password is incorrect.',
                $failure->getMessage(),
                'the message must not distinguish an unknown address from a wrong password'
            );
        }
    }

    public function testAnUnknownAddressStillPerformsAVerification(): void
    {
        $hasher = new RecordingPasswordHasher();

        try {
            (new AuthenticationService($this->accounts, $hasher, 'dummy-hash'))->login('nobody@example.com', 'anything');
        } catch (AuthenticationFailed) {
            // expected
        }

        self::assertSame(
            1,
            $hasher->verifyCalls,
            'without a verification the response time would reveal whether the address exists'
        );
    }

    public function testADisabledAccountFailsWithTheGenericMessage(): void
    {
        $this->seededUser('correct horse battery', 'disabled');
        $hasher = new RecordingPasswordHasher(['correct horse battery' => 'legacy-hash']);

        $this->expectException(AuthenticationFailed::class);

        (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('alice@example.com', 'correct horse battery');
    }

    public function testAnAccountWithoutAPasswordCannotLogIn(): void
    {
        $this->accounts->seed([
            'id' => '7',
            'email' => 'sso@example.com',
            'display_name' => 'SSO user',
            'password_hash' => null,
            'status' => 'active',
            'locale' => 'en',
        ]);

        $hasher = new RecordingPasswordHasher();

        $this->expectException(AuthenticationFailed::class);

        (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('sso@example.com', 'anything');
    }

    public function testAStaleHashIsRehashedOnLogin(): void
    {
        $this->seededUser();
        $hasher = new RecordingPasswordHasher(
            ['correct horse battery' => 'legacy-hash'],
            needsRehash: true
        );

        (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('alice@example.com', 'correct horse battery');

        self::assertCount(1, $this->accounts->hashUpdates);
        self::assertSame('42', $this->accounts->hashUpdates[0]['userId']);
        self::assertNotSame('legacy-hash', $this->accounts->hashUpdates[0]['hash']);
    }

    public function testAFreshHashIsNotRehashed(): void
    {
        $this->seededUser();
        $hasher = new RecordingPasswordHasher(['correct horse battery' => 'legacy-hash']);

        (new AuthenticationService($this->accounts, $hasher, 'dummy'))->login('alice@example.com', 'correct horse battery');

        self::assertSame([], $this->accounts->hashUpdates);
    }

    public function testTheRealHasherWorksWithTheService(): void
    {
        $hasher = new Argon2PasswordHasher();
        $this->accounts->seed([
            'id' => '1',
            'email' => 'bob@example.com',
            'display_name' => 'Bob',
            'password_hash' => $hasher->hash('a genuinely long password'),
            'status' => 'active',
            'locale' => 'en',
        ]);

        $user = (new AuthenticationService($this->accounts, $hasher))->login('bob@example.com', 'a genuinely long password');

        self::assertSame('bob@example.com', $user['email']);
    }

    public function testRegistrationStoresAHashAndReturnsNoSecret(): void
    {
        $hasher = new RecordingPasswordHasher();
        $service = new RegistrationService($this->accounts, $hasher, new PasswordPolicy(), static fn (): string => '99');

        $user = $service->register('carol@example.com', 'Carol', 'a genuinely long password');

        self::assertSame('99', $user['id']);
        self::assertArrayNotHasKey('password_hash', $user, 'the returned account must not carry the hash');
        self::assertSame(1, $this->accounts->count());
    }

    public function testRegistrationRefusesADuplicateAddress(): void
    {
        $this->seededUser();
        $service = new RegistrationService($this->accounts, new RecordingPasswordHasher(), new PasswordPolicy());

        $this->expectException(RegistrationRefused::class);
        $this->expectExceptionMessage('The account could not be created with those details.');

        $service->register('alice@example.com', 'Alice again', 'a genuinely long password');
    }

    public function testRegistrationRefusesAWeakPasswordWithoutRevealingWhy(): void
    {
        $service = new RegistrationService($this->accounts, new RecordingPasswordHasher(), new PasswordPolicy());

        try {
            $service->register('dave@example.com', 'Dave', 'password1234');
            self::fail('expected RegistrationRefused');
        } catch (RegistrationRefused $refusal) {
            self::assertSame('The account could not be created with those details.', $refusal->getMessage());
            self::assertNotSame([], $refusal->violations, 'the caller still gets the reasons, for a form');
        }
    }

    public function testRegistrationRefusesAnInvalidAddress(): void
    {
        $service = new RegistrationService($this->accounts, new RecordingPasswordHasher(), new PasswordPolicy());

        $this->expectException(RegistrationRefused::class);

        $service->register('not-an-email', 'Eve', 'a genuinely long password');
    }

    public function testRegistrationRefusesAPasswordContainingTheAddress(): void
    {
        $service = new RegistrationService($this->accounts, new RecordingPasswordHasher(), new PasswordPolicy());

        $this->expectException(RegistrationRefused::class);

        $service->register('frank@example.com', 'Frank', 'frank-frank-frank');
    }
}
