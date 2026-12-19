<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use RuntimeException;

/**
 * Exception raised when an AI gateway or provider call cannot proceed (AI-001).
 *
 * Exception messages must never include raw provider API keys or credentials (SEC-E-03).
 */
final class AiProviderException extends RuntimeException
{
    public const REASON_AI_DISABLED = 'ai_disabled';
    public const REASON_INVALID_CONFIGURATION = 'invalid_configuration';
    public const REASON_CREDENTIAL_ERROR = 'credential_error';
    public const REASON_TRANSPORT_ERROR = 'transport_error';
    public const REASON_PROVIDER_HTTP_ERROR = 'provider_http_error';
    public const REASON_INVALID_RESPONSE = 'invalid_response';

    public function __construct(
        public readonly string $reasonCode,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function because(string $reasonCode, string $detail, ?\Throwable $previous = null): self
    {
        return new self($reasonCode, sprintf('AI provider error [%s]: %s', $reasonCode, $detail), $previous);
    }
}
