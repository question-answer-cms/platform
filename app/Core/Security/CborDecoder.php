<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Security;

use InvalidArgumentException;

/**
 * A minimal CBOR decoder, sufficient for WebAuthn's `attestationObject` and COSE keys.
 *
 * Deliberately not a general CBOR library: WebAuthn uses definite-length items, and supporting
 * indefinite lengths, tags and floats would add code whose only purpose is to parse input an attacker
 * controls. **Only the subset WebAuthn needs is accepted, and everything else is rejected** — which is
 * the same fail-closed choice the rest of the security core makes.
 */
final class CborDecoder
{
    private int $offset = 0;

    /**
     * @return mixed Scalars, lists and maps.
     *
     * @throws InvalidArgumentException When the input is malformed or uses an unsupported feature.
     */
    public static function decode(string $bytes): mixed
    {
        $decoder = new self();
        $value = $decoder->read($bytes);

        if ($decoder->offset !== strlen($bytes)) {
            throw new InvalidArgumentException('CBOR input has trailing bytes.');
        }

        return $value;
    }

    private function read(string $bytes): mixed
    {
        $initial = $this->readByte($bytes);
        $major = $initial >> 5;
        $additional = $initial & 0x1F;

        return match ($major) {
            0 => $this->readUnsigned($bytes, $additional),
            1 => -1 - $this->readUnsigned($bytes, $additional),
            2 => $this->readBytes($bytes, $additional),
            3 => $this->readText($bytes, $additional),
            4 => $this->readArray($bytes, $additional),
            5 => $this->readMap($bytes, $additional),
            7 => $this->readSimple($additional),
            default => throw new InvalidArgumentException('Unsupported CBOR major type ' . $major . '.'),
        };
    }

    private function readByte(string $bytes): int
    {
        if ($this->offset >= strlen($bytes)) {
            throw new InvalidArgumentException('CBOR input ended unexpectedly.');
        }

        return ord($bytes[$this->offset++]);
    }

    private function readLength(string $bytes, int $additional): int
    {
        if ($additional < 24) {
            return $additional;
        }

        if ($additional === 24) {
            return $this->readByte($bytes);
        }

        if ($additional === 25) {
            return ($this->readByte($bytes) << 8) | $this->readByte($bytes);
        }

        if ($additional === 26) {
            return ($this->readByte($bytes) << 24)
                | ($this->readByte($bytes) << 16)
                | ($this->readByte($bytes) << 8)
                | $this->readByte($bytes);
        }

        throw new InvalidArgumentException('Unsupported CBOR length encoding.');
    }

    private function readUnsigned(string $bytes, int $additional): int
    {
        return $this->readLength($bytes, $additional);
    }

    private function readBytes(string $bytes, int $additional): string
    {
        $length = $this->readLength($bytes, $additional);

        if ($this->offset + $length > strlen($bytes)) {
            throw new InvalidArgumentException('CBOR byte string overruns the input.');
        }

        $value = substr($bytes, $this->offset, $length);
        $this->offset += $length;

        return $value;
    }

    private function readText(string $bytes, int $additional): string
    {
        $value = $this->readBytes($bytes, $additional);

        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('CBOR text string is not valid UTF-8.');
        }

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function readArray(string $bytes, int $additional): array
    {
        $length = $this->readLength($bytes, $additional);

        if ($length > 1024) {
            throw new InvalidArgumentException('CBOR array is too long.');
        }

        $items = [];

        for ($i = 0; $i < $length; $i++) {
            $items[] = $this->read($bytes);
        }

        return $items;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readMap(string $bytes, int $additional): array
    {
        $length = $this->readLength($bytes, $additional);

        if ($length > 1024) {
            throw new InvalidArgumentException('CBOR map is too long.');
        }

        $map = [];

        for ($i = 0; $i < $length; $i++) {
            $key = $this->read($bytes);

            if (!is_int($key) && !is_string($key)) {
                throw new InvalidArgumentException('CBOR map keys must be integers or strings.');
            }

            $map[$key] = $this->read($bytes);
        }

        return $map;
    }

    private function readSimple(int $additional): mixed
    {
        return match ($additional) {
            20 => false,
            21 => true,
            22 => null,
            default => throw new InvalidArgumentException('Unsupported CBOR simple value ' . $additional . '.'),
        };
    }
}
