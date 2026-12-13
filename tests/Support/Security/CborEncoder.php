<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Security;

/**
 * A minimal CBOR encoder for WebAuthn fixtures.
 *
 * The tests need to build the byte strings a browser would send, and hand-writing CBOR is how a fixture
 * becomes wrong in a way that hides a bug. Only the subset the tests use is supported.
 */
final class CborEncoder
{
    public static function int(int $value): string
    {
        return $value >= 0 ? self::unsigned(0, $value) : self::unsigned(1, -1 - $value);
    }

    public static function bytes(string $value): string
    {
        return chr((0x40 | self::lengthOf(strlen($value))) & 0xFF) . self::lengthBytes(strlen($value)) . $value;
    }

    public static function text(string $value): string
    {
        return chr((0x60 | self::lengthOf(strlen($value))) & 0xFF) . self::lengthBytes(strlen($value)) . $value;
    }

    /**
     * @param list<mixed> $items
     */
    public static function list(array $items): string
    {
        $out = chr((0x80 | self::lengthOf(count($items))) & 0xFF) . self::lengthBytes(count($items));

        foreach ($items as $item) {
            $out .= is_int($item) ? self::int($item) : (is_string($item) ? self::text($item) : '');
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $map
     */
    public static function map(array $map): string
    {
        $out = chr((0xA0 | self::lengthOf(count($map))) & 0xFF) . self::lengthBytes(count($map));

        foreach ($map as $key => $value) {
            $out .= is_int($key) ? self::int($key) : self::text((string) $key);
            $out .= match (true) {
                is_int($value) => self::int($value),
                is_string($value) => self::bytes($value),
                is_array($value) => self::map($value),
                default => throw new \InvalidArgumentException('Unsupported CBOR fixture value.'),
            };
        }

        return $out;
    }

    private static function unsigned(int $major, int $value): string
    {
        return chr((($major << 5) | self::lengthOf($value)) & 0xFF) . self::lengthBytes($value);
    }

    private static function lengthOf(int $value): int
    {
        return match (true) {
            $value < 24 => $value,
            $value < 256 => 24,
            $value < 65536 => 25,
            default => 26,
        };
    }

    private static function lengthBytes(int $value): string
    {
        return match (true) {
            $value < 24 => '',
            $value < 256 => chr($value & 0xFF),
            $value < 65536 => pack('n', $value),
            default => pack('N', $value),
        };
    }
}
