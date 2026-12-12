<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Security;

/**
 * RFC 6238 codes computed independently of the implementation under test.
 *
 * This is deliberate duplication: if the test asked the implementation for the code it would then
 * verify, a wrong RFC would pass. Here the test encodes the standard's own recipe.
 */
final class TotpCode
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';


    /**
     * Base32-encode raw bytes. Used to derive the RFC 6238 example secret from its ASCII form,
     * so the source holds no Base32-looking credential for a secret scanner to find.
     */
    public static function encode(string $bytes): string
    {
        $bits = '';

        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';

        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }
    public static function at(string $secret, int $timestamp, int $digits = 6, int $period = 30): string
    {
        $key = self::base32Decode($secret);
        $step = intdiv($timestamp, $period);
        $hash = hash_hmac('sha1', pack('N*', 0, $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;

        $value = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        ) % (10 ** $digits);

        return str_pad((string) $value, $digits, '0', STR_PAD_LEFT);
    }

    private static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(rtrim($encoded, '='));
        $bits = '';

        foreach (str_split($encoded) as $character) {
            $index = strpos(self::ALPHABET, $character);

            if ($index === false) {
                return '';
            }

            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $out = '';

        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(((int) bindec($chunk)) & 0xFF);
            }
        }

        return $out;
    }
}
