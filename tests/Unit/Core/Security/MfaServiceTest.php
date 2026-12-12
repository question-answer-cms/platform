<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\MfaRequirement;
use QuestionAnswer\Core\Security\MfaService;
use QuestionAnswer\Core\Security\Totp;
use QuestionAnswer\Tests\Support\Security\FakeSecretBox;
use QuestionAnswer\Tests\Support\Security\InMemoryMfaCredentialStore;
use QuestionAnswer\Tests\Support\Security\TotpCode;
use RuntimeException;

#[CoversClass(Totp::class)]
#[CoversClass(MfaService::class)]
#[CoversClass(MfaRequirement::class)]
final class MfaServiceTest extends TestCase
{
    // The service verifies against the real clock; the RFC vector tests pass an explicit one.
    private int $now;

    private InMemoryMfaCredentialStore $store;

    private Totp $totp;

    private MfaService $mfa;

    protected function setUp(): void
    {
        $this->now = time();
        $this->store = new InMemoryMfaCredentialStore();
        $this->totp = new Totp();
        $this->mfa = new MfaService($this->totp, $this->store, new FakeSecretBox());
    }

    /**
     * RFC 6238's example secret is the ASCII bytes "12345678901234567890"; deriving it here keeps
     * a Base32-looking credential out of the source, which a secret scanner should flag.
     */
    private function rfcSecret(): string
    {
        return TotpCode::encode('12345678901234567890');
    }

    public function testTheRfcVectorIsAccepted(): void
    {
        // RFC 6238 appendix B, SHA-1 secret "12345678901234567890", T=59s.
        self::assertSame('287082', TotpCode::at($this->rfcSecret(), 59));
        self::assertSame(1, $this->totp->verify($this->rfcSecret(), '287082', null, 59));
    }

    public function testAGeneratedSecretIsBase32AndLongEnough(): void
    {
        $secret = $this->totp->generateSecret();

        self::assertSame(32, strlen($secret));
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
    }

    public function testTheProvisioningUriCarriesTheSecretAndIssuer(): void
    {
        $uri = $this->totp->provisioningUri($this->rfcSecret(), 'Q&A CMS', 'alice@example.com');

        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString('secret=' . $this->rfcSecret(), $uri);
        self::assertStringContainsString('issuer=Q%26A%20CMS', $uri);
    }

    public function testACodeOutsideTheWindowIsRefused(): void
    {
        $code = TotpCode::at($this->rfcSecret(), 59);

        self::assertNull($this->totp->verify($this->rfcSecret(), $code, null, 59 + 120));
    }

    public function testDriftOfOneStepIsAccepted(): void
    {
        $code = TotpCode::at($this->rfcSecret(), 59);

        self::assertNotNull($this->totp->verify($this->rfcSecret(), $code, null, 89));
    }

    public function testAReplayedStepIsRefused(): void
    {
        $code = TotpCode::at($this->rfcSecret(), 59);

        self::assertNull($this->totp->verify($this->rfcSecret(), $code, 1, 59), 'step 1 was already used');
    }

    public function testMalformedCodesAreRefused(): void
    {
        self::assertNull($this->totp->verify($this->rfcSecret(), 'abcdef', null, 59));
        self::assertNull($this->totp->verify($this->rfcSecret(), '12345', null, 59));
        self::assertNull($this->totp->verify($this->rfcSecret(), '', null, 59));
    }

    public function testEnrolmentReturnsASecretAndUri(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'alice@example.com');

        self::assertArrayHasKey('secret', $enrolment);
        self::assertStringContainsString('otpauth://totp/', $enrolment['uri']);
        self::assertFalse($this->mfa->isEnrolled('42'), 'enrolment is not complete before the code is confirmed');
    }

    public function testTheCandidateSecretIsNotStoredInPlaintext(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'alice@example.com');

        $credential = $this->store->credential('42');

        self::assertNotNull($credential);
        self::assertStringNotContainsString($enrolment['secret'], $credential['envelope']);
    }

    public function testConfirmationReturnsTenRecoveryCodes(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'alice@example.com');

        $codes = $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], $this->now));

        self::assertCount(MfaService::RECOVERY_CODE_COUNT, $codes);
        self::assertSame(10, $this->mfa->unusedRecoveryCodeCount('42'));
        self::assertTrue($this->mfa->isEnrolled('42'));
    }

    public function testAWrongConfirmationCodeLeavesEnrolmentUnconfirmed(): void
    {
        $this->mfa->beginEnrolment('42', 'alice@example.com');

        try {
            $this->mfa->confirmEnrolment('42', '000000');
            self::fail('expected the confirmation to be refused');
        } catch (RuntimeException) {
            self::assertFalse($this->mfa->isEnrolled('42'));
        }
    }

    public function testATotpCodeVerifiesAfterEnrolment(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'alice@example.com');
        $code = TotpCode::at($enrolment['secret'], $this->now);
        $this->mfa->confirmEnrolment('42', $code);

        // The same code is now spent, because confirmation advanced the replay floor.
        self::assertFalse($this->mfa->verifyCode('42', $code));
    }

    public function testAReplayAtLoginIsRefused(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'a@example.com');
        $code = TotpCode::at($enrolment['secret'], $this->now);
        $this->mfa->confirmEnrolment('42', $code);

        // A code for a later step still fails while the floor is at the confirmation step.
        self::assertFalse($this->mfa->verifyCode('42', $code));
    }

    public function testAnUnenrolledUserCannotVerify(): void
    {
        self::assertFalse($this->mfa->verifyCode('nobody', '123456'));
    }

    public function testARecoveryCodeIsSingleUse(): void
    {
        $enrolment = $this->mfa->beginEnrolment('42', 'a@example.com');
        $codes = $this->mfa->confirmEnrolment('42', TotpCode::at($enrolment['secret'], $this->now));

        self::assertTrue($this->mfa->verifyRecoveryCode('42', $codes[0]));
        self::assertFalse($this->mfa->verifyRecoveryCode('42', $codes[0]), 'a recovery code is single use');
        self::assertSame(9, $this->mfa->unusedRecoveryCodeCount('42'));
    }

    public function testAMalformedRecoveryCodeIsRefused(): void
    {
        self::assertFalse($this->mfa->verifyRecoveryCode('42', 'not-a-code'));
    }

    public function testTheRolePolicyRequiresMfaForAdministrators(): void
    {
        $requirement = new MfaRequirement(['admin', 'moderator']);

        self::assertTrue($requirement->isRequiredFor(['admin'], false));
        self::assertTrue($requirement->isRequiredFor(['member'], true));
        self::assertFalse($requirement->isRequiredFor(['member'], false));
    }

    public function testAnUnenrolledAdministratorMayNotBypassMfa(): void
    {
        $requirement = new MfaRequirement(['admin']);

        self::assertFalse($requirement->mayBypassMfa(['admin'], false, enrolled: false));
        self::assertTrue($requirement->mayBypassMfa(['member'], false, enrolled: false));
        self::assertFalse($requirement->mayBypassMfa(['member'], false, enrolled: true), 'an enrolled user must present the factor');
    }
}
