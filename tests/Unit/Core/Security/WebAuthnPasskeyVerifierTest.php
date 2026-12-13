<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\CborDecoder;
use QuestionAnswer\Core\Security\CoseKey;
use QuestionAnswer\Core\Security\WebAuthnPasskeyVerifier;
use QuestionAnswer\Tests\Support\Security\CborEncoder;
use QuestionAnswer\Tests\Support\Security\WebAuthnFixture;

#[CoversClass(WebAuthnPasskeyVerifier::class)]
#[CoversClass(CoseKey::class)]
#[CoversClass(CborDecoder::class)]
final class WebAuthnPasskeyVerifierTest extends TestCase
{
    private const ORIGIN = 'https://example.com';

    private const RP_ID = 'example.com';

    private WebAuthnPasskeyVerifier $verifier;

    protected function setUp(): void
    {
        $this->verifier = new WebAuthnPasskeyVerifier();
    }

    private function challenge(): string
    {
        return $this->verifier->createChallenge();
    }

    public function testAChallengeIsAtLeast32BytesOfBase64Url(): void
    {
        $challenge = $this->challenge();

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $challenge);

        $decoded = base64_decode(strtr($challenge, '-_', '+/'), true);

        self::assertIsString($decoded);
        self::assertGreaterThanOrEqual(32, strlen($decoded));
    }

    public function testTwoChallengesDiffer(): void
    {
        self::assertNotSame($this->challenge(), $this->challenge());
    }

    public function testAnEs256RegistrationIsVerified(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $credentialId = random_bytes(32);

        $authData = $fixture->authenticatorData(self::RP_ID, 0x45, 0, $credentialId);
        $result = $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, self::ORIGIN),
            $fixture->attestationObject($authData),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );

        self::assertSame($fixture->base64Url($credentialId), $result['credentialId']);
        self::assertSame(-7, $result['algorithm']);
        self::assertSame($fixture->coseKey, $result['publicKeyCose']);
        self::assertTrue($result['userVerified']);
    }

    public function testAnRs256RegistrationIsVerified(): void
    {
        $fixture = WebAuthnFixture::rs256();
        $challenge = $this->challenge();

        $authData = $fixture->authenticatorData(self::RP_ID, 0x45, 0, random_bytes(32));

        $result = $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, self::ORIGIN),
            $fixture->attestationObject($authData),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );

        self::assertSame(-257, $result['algorithm']);
        self::assertTrue($result['userVerified']);
    }

    public function testUserVerificationIsEnforcedWhenAskedFor(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        // 0x41 is presence + attested data, with the UV flag deliberately absent.
        $authData = $fixture->authenticatorData(self::RP_ID, 0x41, 0, random_bytes(32));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('did not verify the user');

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, self::ORIGIN),
            $fixture->attestationObject($authData),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
            requireUserVerification: true,
        );
    }

    public function testUserPresenceIsRequired(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $authData = $fixture->authenticatorData(self::RP_ID, 0x45, 0, random_bytes(32));

        $data = $authData;
        $data[32] = chr(0x45 & ~0x01);

        $this->expectException(\RuntimeException::class);

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, self::ORIGIN),
            $fixture->attestationObject($data),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testAWrongChallengeIsRefused(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('challenge');

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $this->challenge(), self::ORIGIN),
            $fixture->attestationObject($fixture->authenticatorData(self::RP_ID, 0x45, 0, random_bytes(32))),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testAForeignOriginIsRefused(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('origin');

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, 'https://evil.example.com'),
            $fixture->attestationObject($fixture->authenticatorData(self::RP_ID, 0x45, 0, random_bytes(32))),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testASubdomainOfTheOriginIsNotAccepted(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();

        $this->expectException(\RuntimeException::class);

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, 'https://example.com.evil.test'),
            $fixture->attestationObject($fixture->authenticatorData(self::RP_ID, 0x45, 0, random_bytes(32))),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testAForeignRpIdIsRefused(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $authData = $fixture->authenticatorData('other.example', 0x45, 0, random_bytes(32));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RP ID');

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.create', $challenge, self::ORIGIN),
            $fixture->attestationObject($authData),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testTheWrongCeremonyTypeIsRefused(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ceremony type');

        $this->verifier->verifyRegistration(
            $fixture->clientDataJson('webauthn.get', $challenge, self::ORIGIN),
            $fixture->attestationObject($fixture->authenticatorData(self::RP_ID, 0x45, 0, random_bytes(32))),
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testAnAssertionIsVerified(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $clientData = $fixture->clientDataJson('webauthn.get', $challenge, self::ORIGIN);
        $authData = $fixture->authenticatorData(self::RP_ID, 0x05, 7);

        $result = $this->verifier->verifyAssertion(
            $clientData,
            $authData,
            $fixture->sign($authData . hash('sha256', $clientData, true)),
            $fixture->coseKey,
            6,
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );

        self::assertSame(7, $result['signCount']);
    }

    public function testATamperedSignatureIsRefused(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $clientData = $fixture->clientDataJson('webauthn.get', $challenge, self::ORIGIN);
        $authData = $fixture->authenticatorData(self::RP_ID, 0x05, 7);
        $signature = $fixture->sign($authData . hash('sha256', $clientData, true));
        $signature[8] = chr(ord($signature[8]) ^ 0xFF);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('signature');

        $this->verifier->verifyAssertion(
            $clientData,
            $authData,
            $signature,
            $fixture->coseKey,
            6,
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testANonIncreasingCounterIsTreatedAsAClone(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $clientData = $fixture->clientDataJson('webauthn.get', $challenge, self::ORIGIN);
        $authData = $fixture->authenticatorData(self::RP_ID, 0x05, 7);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cloned');

        $this->verifier->verifyAssertion(
            $clientData,
            $authData,
            $fixture->sign($authData . hash('sha256', $clientData, true)),
            $fixture->coseKey,
            7,
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }

    public function testAZeroCounterIsAllowedWhenBothSidesAreZero(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $clientData = $fixture->clientDataJson('webauthn.get', $challenge, self::ORIGIN);
        $authData = $fixture->authenticatorData(self::RP_ID, 0x05, 0);

        $result = $this->verifier->verifyAssertion(
            $clientData,
            $authData,
            $fixture->sign($authData . hash('sha256', $clientData, true)),
            $fixture->coseKey,
            0,
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );

        self::assertSame(0, $result['signCount']);
    }

    public function testAnUnsupportedAlgorithmIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CoseKey::fromCose(CborEncoder::map([1 => 2, 3 => -999, -1 => 1]));
    }

    public function testMalformedCborIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CborDecoder::decode("\xff\xff");
    }

    public function testTrailingCborBytesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CborDecoder::decode(CborEncoder::int(1) . CborEncoder::int(2));
    }

    public function testAnAssertionMayNotCarryAttestedData(): void
    {
        $fixture = WebAuthnFixture::es256();
        $challenge = $this->challenge();
        $clientData = $fixture->clientDataJson('webauthn.get', $challenge, self::ORIGIN);
        $authData = $fixture->authenticatorData(self::RP_ID, 0x45, 5, random_bytes(32));

        $this->expectException(\RuntimeException::class);

        $this->verifier->verifyAssertion(
            $clientData,
            $authData,
            $fixture->sign($authData . hash('sha256', $clientData, true)),
            $fixture->coseKey,
            4,
            $challenge,
            self::ORIGIN,
            self::RP_ID,
        );
    }
}
