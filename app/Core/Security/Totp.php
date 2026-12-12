<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Security\TotpVerifier;

/**
 * RFC 6238 TOTP over RFC 4648 Base32, 30-second steps, 6 digits, SHA-1.
 *
 * Three rules carry the security:
 *
 * 1. **A bounded window.** At most one step either side of now — generous enough for clock drift on
 *    a phone, narrow enough that a code is not usable for minutes.
 * 2. **Replay protection by time step, not by equality.** `verify()` returns the matched step, and
 *    the caller persists it as a floor; a code that matches a step at or below the floor is refused
 *    even though the code itself is valid. Comparing codes for equality cannot express that.
 * 3. **A secret of at least 160 bits** from `random_bytes`, never derived from a user value.
 */
final class Totp implements TotpVerifier
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const DIGITS = 6;

    private const PERIOD = 30;

    private const SECRET_BYTES = 20;

    public function __construct(
        private readonly int $allowedDriftSteps = 1,
    ) {
    }

    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(self::SECRET_BYTES));
    }

    public function provisioningUri(string $secret, string $issuer, string $accountLabel): string
    {
        if ($secret === '' || preg_match('/^[A-Z2-7]+=*$/', $secret) !== 1) {
            throw new InvalidArgumentException('The TOTP secret is not valid Base32.');
        }

        if ($issuer === '' || $accountLabel === '') {
            throw new InvalidArgumentException('A TOTP provisioning URI needs an issuer and an account label.');
        }

        $label = rawurlencode($issuer) . ':' . rawurlencode($accountLabel);

        return 'otpauth://totp/' . $label . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    public function verify(
        string $secret,
        string $code,
        ?int $lastUsedTimeStep = null,
        ?int $timestamp = null,
    ): ?int {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        $key = $this->base32Decode($secret);

        if ($key === '') {
            return null;
        }

        $now = $timestamp ?? time();
        $currentStep = intdiv($now, self::PERIOD);

        // Check the drift window from the *newest* step backwards, so two codes that both match are
        // resolved to the later one and the floor advances as far as possible.
        for ($offset = $this->allowedDriftSteps; $offset >= -$this->allowedDriftSteps; $offset--) {
            $step = $currentStep + $offset;

            if ($this->codeForStep($key, $step) === $code) {
                if ($lastUsedTimeStep !== null && $step <= $lastUsedTimeStep) {
                    return null;
                }

                return $step;
            }
        }

        return null;
    }

    private function codeForStep(string $key, int $step): string
    {
        $binaryStep = pack('N*', 0, $step);
        $hash = hash_hmac('sha1', $binaryStep, $key, true);
        $offset = ord($hash[19]) & 0x0F;

        $value = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        ) % (10 ** self::DIGITS);

        return str_pad((string) $value, self::DIGITS, '0', STR_PAD_LEFT);
    }

    private function base32Encode(string $bytes): string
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

    private function base32Decode(string $encoded): string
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
