<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Logging;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Logging\SecretRedactor;
use Stringable;

#[CoversClass(SecretRedactor::class)]
final class SecretRedactorTest extends TestCase
{
    public function testARegisteredSecretIsReplacedEverywhere(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('hunter2-super-secret');

        self::assertSame(
            'login failed for ' . SecretRedactor::PLACEHOLDER,
            $redactor->redactString('login failed for hunter2-super-secret')
        );
    }

    public function testEveryOccurrenceIsReplaced(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('abc123def');

        self::assertSame(
            '[REDACTED] and [REDACTED]',
            $redactor->redactString('abc123def and abc123def')
        );
    }

    public function testSeveralSecretsAreAllReplaced(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('first-secret');
        $redactor->registerSecret('second-secret');

        $redacted = $redactor->redactString('first-secret then second-secret');

        self::assertStringNotContainsString('first-secret', $redacted);
        self::assertStringNotContainsString('second-secret', $redacted);
    }

    public function testASecretContainingAnotherIsReplacedAsAWhole(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('secret');
        $redactor->registerSecret('my-secret-value');

        self::assertSame(SecretRedactor::PLACEHOLDER, $redactor->redactString('my-secret-value'));
    }

    public function testAShortSecretIsIgnoredRatherThanCorruptingEveryMessage(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('ab');

        self::assertSame('a table', $redactor->redactString('a table'));
        self::assertFalse($redactor->hasSecrets());
    }

    public function testRegisteringTheSameSecretTwiceIsHarmless(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('repeat-me');
        $redactor->registerSecret('repeat-me');

        self::assertSame(SecretRedactor::PLACEHOLDER, $redactor->redactString('repeat-me'));
        self::assertTrue($redactor->hasSecrets());
    }

    public function testASensitiveKeyIsRedactedWhateverItsValueLooksLike(): void
    {
        $redactor = new SecretRedactor();

        $redacted = $redactor->redactContext([
            'password' => 'short',
            'token' => 'abc',
            'authorization' => 'Basic x',
            'cookie' => 'session=1',
            'username' => 'alice',
        ]);

        self::assertSame(SecretRedactor::PLACEHOLDER, $redacted['password']);
        self::assertSame(SecretRedactor::PLACEHOLDER, $redacted['token']);
        self::assertSame(SecretRedactor::PLACEHOLDER, $redacted['authorization']);
        self::assertSame(SecretRedactor::PLACEHOLDER, $redacted['cookie']);
        self::assertSame('alice', $redacted['username'], 'non-sensitive keys keep their value');
    }

    public function testSensitiveKeysAreMatchedCaseInsensitivelyAndBySubstring(): void
    {
        $redactor = new SecretRedactor();

        $redacted = $redactor->redactContext([
            'DB_PASSWORD' => 'p',
            'user_api_key' => 'k',
            'client_secret' => 's',
            'csrf_token' => 't',
        ]);

        foreach (['DB_PASSWORD', 'user_api_key', 'client_secret', 'csrf_token'] as $key) {
            self::assertSame(SecretRedactor::PLACEHOLDER, $redacted[$key], $key . ' must be redacted');
        }
    }

    public function testNestedContextIsRedactedAtEveryDepth(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('deep-secret-value');

        $redacted = $redactor->redactContext([
            'request' => [
                'headers' => ['authorization' => 'Bearer abc', 'accept' => 'text/html'],
                'body' => ['note' => 'token deep-secret-value here'],
            ],
        ]);

        /** @var array<string, mixed> $request */
        $request = $redacted['request'];
        /** @var array<string, mixed> $headers */
        $headers = $request['headers'];
        /** @var array<string, mixed> $body */
        $body = $request['body'];

        self::assertSame(SecretRedactor::PLACEHOLDER, $headers['authorization']);
        self::assertSame('text/html', $headers['accept']);
        self::assertStringNotContainsString('deep-secret-value', (string) $body['note']);
    }

    public function testNonStringScalarsArePreserved(): void
    {
        $redacted = (new SecretRedactor())->redactContext(['count' => 3, 'ratio' => 0.5, 'ok' => true, 'none' => null]);

        self::assertSame(['count' => 3, 'ratio' => 0.5, 'ok' => true, 'none' => null], $redacted);
    }

    public function testAnObjectIsReplacedByItsTypeRatherThanLeaked(): void
    {
        $redacted = (new SecretRedactor())->redactContext(['user' => new \stdClass()]);

        self::assertSame('[object stdClass]', $redacted['user']);
    }

    public function testAStringableObjectIsRedactedAsAString(): void
    {
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return 'the secret is s3cr3t-value';
            }
        };

        $redactor = new SecretRedactor();
        $redactor->registerSecret('s3cr3t-value');

        $redacted = $redactor->redactContext(['value' => $value]);

        self::assertStringNotContainsString('s3cr3t-value', (string) $redacted['value']);
    }

    public function testABearerTokenIsScrubbedWithoutBeingRegistered(): void
    {
        $redacted = (new SecretRedactor())->redactString('Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig');

        self::assertStringContainsString(SecretRedactor::PLACEHOLDER, $redacted);
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $redacted);
    }

    public function testCredentialsInAUrlAreScrubbed(): void
    {
        $redacted = (new SecretRedactor())->redactString('connecting to mysql://qa_user:sup3rpass@db.internal:3306/qa');

        self::assertStringNotContainsString('sup3rpass', $redacted);
        self::assertStringContainsString('db.internal', $redacted, 'the host stays readable');
    }

    public function testAPasswordAssignmentIsScrubbed(): void
    {
        $redacted = (new SecretRedactor())->redactString('login attempt password=letmein123&user=alice');

        self::assertStringNotContainsString('letmein123', $redacted);
        self::assertStringContainsString('user=alice', $redacted);
    }

    public function testOrdinaryTextIsLeftAlone(): void
    {
        $redactor = new SecretRedactor();
        $redactor->registerSecret('a-real-secret');

        self::assertSame(
            'Route /questions/42 answered in 12 ms',
            $redactor->redactString('Route /questions/42 answered in 12 ms')
        );
    }
}
