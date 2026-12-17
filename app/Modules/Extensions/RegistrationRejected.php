<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Extensions;

use RuntimeException;

/**
 * Thrown when an extension's service, route, or listener registration violates safety rules (EXT-003).
 */
final class RegistrationRejected extends RuntimeException
{
    public const REASON_CORE_ROUTE_SHADOWING = 'core_route_shadowing';
    public const REASON_DUPLICATE_EXTENSION_ROUTE = 'duplicate_extension_route';
    public const REASON_SECURITY_PRIMITIVE_CONFIRMATION_REQUIRED = 'security_primitive_confirmation_required';
    public const REASON_INVALID_ROUTE = 'invalid_route';
    public const REASON_INVALID_LISTENER = 'invalid_listener';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(string $reasonCode, string $detail): self
    {
        return new self($reasonCode, sprintf('Extension registration rejected (%s): %s', $reasonCode, $detail));
    }
}
