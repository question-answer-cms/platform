<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Http;

use RuntimeException;

/**
 * An outbound destination was refused.
 *
 * Thrown before any socket is opened: the address was checked, and it is not one the application is
 * allowed to reach.
 */
final class UnsafeDestination extends RuntimeException
{
    public static function forAddress(string $address): self
    {
        return new self('The destination address is not permitted.');
    }

    public static function forScheme(string $scheme): self
    {
        return new self('The URL scheme "' . $scheme . '" is not permitted for outbound requests.');
    }
}
