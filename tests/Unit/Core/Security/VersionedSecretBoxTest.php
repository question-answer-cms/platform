<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\DecryptionFailed;
use QuestionAnswer\Core\Security\VersionedSecretBox;
use QuestionAnswer\Tests\Support\Security\HmacAead;

#[CoversClass(VersionedSecretBox::class)]
#[CoversClass(DecryptionFailed::class)]
final class VersionedSecretBoxTest extends TestCase
{
    private const KEY_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const KEY_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function box(int $active = 1): VersionedSecretBox
    {
        return new VersionedSecretBox(new HmacAead(), [1 => self::KEY_A], $active);
    }

    public function testItRoundTripsASecretBoundToItsContext(): void
    {
        $box = $this->box();

        $envelope = $box->encrypt('totp-seed-value', 'totp:42');

        self::assertSame('totp-seed-value', $box->decrypt($envelope, 'totp:42'));
    }

    public function testTheEnvelopeIsAsciiAndVersioned(): void
    {
        $envelope = $this->box()->encrypt('secret', 'totp:42');

        self::assertMatchesRegularExpression('/^v1\.\d+\.[A-Za-z0-9_-]+$/', $envelope);
        self::assertStringNotContainsString('secret', $envelope, 'the envelope must not carry the plaintext');
    }

    public function testTheEnvelopeCarriesTheActiveKeyId(): void
    {
        $box = new VersionedSecretBox(new HmacAead(), [7 => self::KEY_A], 7);

        self::assertStringStartsWith('v1.7.', $box->encrypt('secret', 'totp:42'));
    }

    public function testTwoEncryptionsOfTheSameSecretDiffer(): void
    {
        $box = $this->box();

        self::assertNotSame(
            $box->encrypt('secret', 'totp:42'),
            $box->encrypt('secret', 'totp:42'),
            'a random nonce per message must make identical plaintexts indistinguishable'
        );
    }

    public function testAnEmptySecretIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->box()->encrypt('', 'totp:42');
    }

    public function testEmptyAssociatedDataIsRefusedWhenEncrypting(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->box()->encrypt('secret', '');
    }

    public function testEmptyAssociatedDataIsRefusedWhenDecrypting(): void
    {
        $box = $this->box();
        $envelope = $box->encrypt('secret', 'totp:42');

        $this->expectException(InvalidArgumentException::class);

        $box->decrypt($envelope, '');
    }

    public function testADifferentContextFailsToDecrypt(): void
    {
        $box = $this->box();
        $envelope = $box->encrypt('totp-seed', 'totp:42');

        $this->expectException(DecryptionFailed::class);

        $box->decrypt($envelope, 'totp:43');
    }

    public function testATamperedCiphertextFails(): void
    {
        $box = $this->box();
        $envelope = $box->encrypt('totp-seed', 'totp:42');

        [$version, $keyId, $payload] = explode('.', $envelope);
        $raw = base64_decode(strtr($payload, '-_', '+/') . str_repeat('=', (4 - strlen($payload) % 4) % 4), true);
        self::assertIsString($raw);

        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0xFF);
        $tampered = $version . '.' . $keyId . '.' . rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        $this->expectException(DecryptionFailed::class);

        $box->decrypt($tampered, 'totp:42');
    }

    public function testATruncatedEnvelopeFails(): void
    {
        $box = $this->box();

        $this->expectException(DecryptionFailed::class);

        $box->decrypt('v1.1.abcd', 'totp:42');
    }

    public function testAnUnknownKeyIdFails(): void
    {
        $box = $this->box();
        $envelope = $box->encrypt('secret', 'totp:42');

        $parts = explode('.', $envelope);
        $forged = $parts[0] . '.9.' . $parts[2];

        $this->expectException(DecryptionFailed::class);

        $box->decrypt($forged, 'totp:42');
    }

    public function testAnEnvelopeFromAnotherFormatFails(): void
    {
        $this->expectException(DecryptionFailed::class);

        $this->box()->decrypt('not-an-envelope', 'totp:42');
    }

    public function testANonNumericKeyIdFails(): void
    {
        $this->expectException(DecryptionFailed::class);

        $this->box()->decrypt('v1.abc.ZGVhZGJlZWY', 'totp:42');
    }

    public function testTheFailureMessageDoesNotLeakTheSecret(): void
    {
        $box = $this->box();
        $envelope = $box->encrypt('super-secret-plaintext', 'totp:42');

        try {
            $box->decrypt($envelope, 'other:1');
            self::fail('expected a failure');
        } catch (DecryptionFailed $failure) {
            self::assertStringNotContainsString('super-secret-plaintext', $failure->getMessage());
            self::assertStringNotContainsString(self::KEY_A, $failure->getMessage());
        }
    }

    public function testNeedsReencryptIsFalseForTheActiveKey(): void
    {
        $box = $this->box();

        self::assertFalse($box->needsReencrypt($box->encrypt('secret', 'totp:42')));
    }

    public function testNeedsReencryptIsTrueForARetiredKey(): void
    {
        $box = $this->box();
        $old = $box->encrypt('secret', 'totp:42');

        $rotated = $box->withKey(2, self::KEY_B);

        self::assertTrue($rotated->needsReencrypt($old));
        self::assertFalse($rotated->needsReencrypt($rotated->encrypt('secret', 'totp:42')));
    }

    public function testNeedsReencryptIsTrueForAnUnreadableEnvelope(): void
    {
        self::assertTrue($this->box()->needsReencrypt('garbage'));
    }

    public function testRotationEncryptsWithTheNewKeyAndStillReadsTheOldOne(): void
    {
        $box = $this->box();
        $old = $box->encrypt('legacy-secret', 'totp:42');

        $rotated = $box->withKey(2, self::KEY_B);

        self::assertStringStartsWith('v1.2.', $rotated->encrypt('new-secret', 'totp:42'));
        self::assertSame('legacy-secret', $rotated->decrypt($old, 'totp:42'), 'an old envelope must stay readable during rotation');
        self::assertSame([1, 2], $rotated->keyIds());
        self::assertSame(2, $rotated->activeKeyId());
    }

    public function testReencryptMovesAnEnvelopeToTheActiveKey(): void
    {
        $box = $this->box();
        $old = $box->encrypt('secret', 'totp:42');

        $rotated = $box->withKey(2, self::KEY_B);
        $fresh = $rotated->reencrypt($old, 'totp:42');

        self::assertStringStartsWith('v1.2.', $fresh);
        self::assertFalse($rotated->needsReencrypt($fresh));
        self::assertSame('secret', $rotated->decrypt($fresh, 'totp:42'));
    }

    public function testAnOldEnvelopeFailsOnceItsKeyIsRemoved(): void
    {
        $box = $this->box();
        $old = $box->encrypt('secret', 'totp:42');

        $onlyNew = new VersionedSecretBox(new HmacAead(), [2 => self::KEY_B], 2);

        $this->expectException(DecryptionFailed::class);

        $onlyNew->decrypt($old, 'totp:42');
    }

    public function testAddingAKeyWithoutActivatingItKeepsTheActiveId(): void
    {
        $box = $this->box()->withKey(2, self::KEY_B, makeActive: false);

        self::assertSame(1, $box->activeKeyId());
        self::assertStringStartsWith('v1.1.', $box->encrypt('secret', 'totp:42'));
    }

    public function testAKeyOfTheWrongLengthIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VersionedSecretBox(new HmacAead(), [1 => 'too-short'], 1);
    }

    public function testAnActiveKeyThatDoesNotExistIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VersionedSecretBox(new HmacAead(), [1 => self::KEY_A], 9);
    }

    public function testNoKeysAtAllIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VersionedSecretBox(new HmacAead(), [], 1);
    }

    public function testBinarySecretsRoundTrip(): void
    {
        $box = $this->box();
        $plaintext = random_bytes(1024) . "\0\0tail";

        self::assertSame($plaintext, $box->decrypt($box->encrypt($plaintext, 'dkim:example.com'), 'dkim:example.com'));
    }

    public function testALongSecretRoundTrips(): void
    {
        $box = $this->box();
        $plaintext = str_repeat('x', 20000);

        self::assertSame($plaintext, $box->decrypt($box->encrypt($plaintext, 'smtp:default'), 'smtp:default'));
    }
}
