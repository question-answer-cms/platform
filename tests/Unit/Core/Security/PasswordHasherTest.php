<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Security\PasswordHasher;
use QuestionAnswer\Core\Security\Argon2PasswordHasher;
use QuestionAnswer\Core\Security\CommonPasswordChecker;
use QuestionAnswer\Core\Security\PasswordPolicy;
use QuestionAnswer\Core\Security\WeakPassword;

#[CoversClass(Argon2PasswordHasher::class)]
#[CoversClass(PasswordPolicy::class)]
#[CoversClass(CommonPasswordChecker::class)]
#[CoversClass(WeakPassword::class)]
final class PasswordHasherTest extends TestCase
{
    private function hasher(): Argon2PasswordHasher
    {
        return new Argon2PasswordHasher();
    }

    public function testTheHasherImplementsTheContract(): void
    {
        self::assertInstanceOf(PasswordHasher::class, $this->hasher());
    }

    public function testItHashesAndVerifies(): void
    {
        $hash = $this->hasher()->hash('correct horse battery staple');

        self::assertNotSame('correct horse battery staple', $hash);
        self::assertTrue($this->hasher()->verify('correct horse battery staple', $hash));
        self::assertFalse($this->hasher()->verify('wrong password', $hash));
    }

    public function testTheSamePasswordHashesDifferentlyEachTime(): void
    {
        $hasher = $this->hasher();

        self::assertNotSame(
            $hasher->hash('correct horse battery staple'),
            $hasher->hash('correct horse battery staple'),
            'a per-hash salt must make identical passwords indistinguishable'
        );
    }

    public function testArgon2idIsUsedWhenAvailableOthersBcryptIsReported(): void
    {
        $hasher = $this->hasher();

        if (defined('PASSWORD_ARGON2ID')) {
            self::assertSame(Argon2PasswordHasher::ARGON2ID, $hasher->algorithm());
            self::assertFalse($hasher->isUsingFallback());
            self::assertStringStartsWith('$argon2id$', $hasher->hash('correct horse battery staple'));
        } else {
            self::assertSame(Argon2PasswordHasher::BCRYPT, $hasher->algorithm());
            self::assertTrue($hasher->isUsingFallback(), 'a fallback must be reported, not hidden');
            self::assertStringStartsWith('$2y$', $hasher->hash('correct horse battery staple'));
        }
    }

    public function testAFreshHashDoesNotNeedRehashing(): void
    {
        $hasher = $this->hasher();

        self::assertFalse($hasher->needsRehash($hasher->hash('correct horse battery staple')));
    }

    public function testAnUnknownAlgorithmNeedsRehashing(): void
    {
        self::assertTrue($this->hasher()->needsRehash('$not-a-real-hash$'));
    }

    public function testThePolicyAcceptsATwelveCharacterPassword(): void
    {
        self::assertSame([], (new PasswordPolicy())->violations(str_repeat('a', 12)));
    }

    public function testThePolicyRejectsAShortPassword(): void
    {
        $violations = (new PasswordPolicy())->violations(str_repeat('a', 11));

        self::assertContains('Use at least 12 characters.', $violations);
    }

    public function testThePolicyRejectsAnOverlongPassword(): void
    {
        $violations = (new PasswordPolicy())->violations(str_repeat('a', 129));

        self::assertContains('Use at most 128 characters.', $violations);
    }

    public function testThePolicyRejectsACommonPasswordCaseInsensitively(): void
    {
        $policy = new PasswordPolicy();

        self::assertNotSame([], $policy->violations('Password1234'));
        self::assertNotSame([], $policy->violations('PASSWORD1234'));
    }

    public function testThePolicyRejectsAPasswordContainingTheEmailLocalPart(): void
    {
        $violations = (new PasswordPolicy())->violations('alice-in-wonderland', 'alice@example.com');

        self::assertContains('The password must not contain your email.', $violations);
    }

    public function testThePolicyRejectsAPasswordContainingTheHandle(): void
    {
        $violations = (new PasswordPolicy())->violations('my-name-is-fred', 'alice@example.com', 'fred');

        self::assertContains('The password must not contain your handle.', $violations);
    }

    public function testAVeryShortHandleIsNotChecked(): void
    {
        self::assertTrue((new PasswordPolicy())->isAcceptable('ab-cd-ef-gh-ij', 'alice@example.com', 'ab'));
    }

    public function testEveryViolationIsReportedAtOnce(): void
    {
        $violations = (new PasswordPolicy())->violations('short', 'short@example.com');

        self::assertGreaterThan(1, count($violations), 'a form should be able to show all the reasons');
    }

    public function testABlankPasswordIsRejected(): void
    {
        self::assertContains('The password must not be blank.', (new PasswordPolicy())->violations(str_repeat(' ', 12)));
    }

    public function testAssertStrongThrowsWithItsViolations(): void
    {
        try {
            (new PasswordPolicy())->assertStrong('short');
            self::fail('expected WeakPassword');
        } catch (WeakPassword $weak) {
            self::assertNotSame([], $weak->violations());
            self::assertStringContainsString('12 characters', $weak->getMessage());
        }
    }

    public function testTheCommonListIsCaseInsensitive(): void
    {
        $checker = new CommonPasswordChecker();

        self::assertTrue($checker->isCommon('password'));
        self::assertTrue($checker->isCommon('PaSsWoRd'));
        self::assertFalse($checker->isCommon('a-perfectly-fine-password'));
    }

    public function testTheCommonListCanBeReplaced(): void
    {
        $checker = new CommonPasswordChecker(['acme-default']);

        self::assertTrue($checker->isCommon('acme-default'));
        self::assertFalse($checker->isCommon('password'), 'a replacement corpus replaces the starter list');
        self::assertSame(1, $checker->size());
    }
}
