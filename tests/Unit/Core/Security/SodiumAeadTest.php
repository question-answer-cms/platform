<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Security;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Core\Security\DecryptionFailed;
use QuestionAnswer\Core\Security\SodiumAead;

/**
 * The real primitive. These tests are skipped where `ext-sodium` is missing and run in CI, where
 * `composer.json` requires it.
 */
#[CoversClass(SodiumAead::class)]
final class SodiumAeadTest extends TestCase
{
    private function aead(): SodiumAead
    {
        if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            // A skip is right on a developer machine without the extension, but in CI a missing
            // sodium would silently disable every test of the real primitive — so fail there.
            if (getenv('CI') !== false && getenv('CI') !== '') {
                self::fail('ext-sodium must be available in CI: composer.json requires it.');
            }

            self::markTestSkipped('ext-sodium is not available in this environment.');
        }

        return new SodiumAead();
    }

    public function testItReportsTheXChaCha20NonceAndKeyLengths(): void
    {
        $aead = $this->aead();

        self::assertSame(24, $aead->nonceLength());
        self::assertSame(32, $aead->keyLength());
    }

    public function testItRoundTripsWithAssociatedData(): void
    {
        $aead = $this->aead();
        $key = random_bytes(32);
        $nonce = random_bytes(24);

        $ciphertext = $aead->seal('a-secret', 'totp:42', $nonce, $key);

        self::assertNotSame('a-secret', $ciphertext);
        self::assertSame('a-secret', $aead->open($ciphertext, 'totp:42', $nonce, $key));
    }

    public function testMismatchedAssociatedDataFails(): void
    {
        $aead = $this->aead();
        $key = random_bytes(32);
        $nonce = random_bytes(24);
        $ciphertext = $aead->seal('a-secret', 'totp:42', $nonce, $key);

        $this->expectException(DecryptionFailed::class);

        $aead->open($ciphertext, 'totp:43', $nonce, $key);
    }

    public function testTamperedCiphertextFails(): void
    {
        $aead = $this->aead();
        $key = random_bytes(32);
        $nonce = random_bytes(24);
        $ciphertext = $aead->seal('a-secret', 'totp:42', $nonce, $key);

        $ciphertext[0] = chr(ord($ciphertext[0]) ^ 0xFF);

        $this->expectException(DecryptionFailed::class);

        $aead->open($ciphertext, 'totp:42', $nonce, $key);
    }

    public function testTheWrongKeyFails(): void
    {
        $aead = $this->aead();
        $nonce = random_bytes(24);
        $ciphertext = $aead->seal('a-secret', 'totp:42', $nonce, random_bytes(32));

        $this->expectException(DecryptionFailed::class);

        $aead->open($ciphertext, 'totp:42', $nonce, random_bytes(32));
    }
}
