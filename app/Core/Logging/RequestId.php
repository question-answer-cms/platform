<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

/**
 * A correlation ID for one unit of work, generated or adopted from a trusted header.
 *
 * The value is validated rather than trusted: a header is attacker-controlled, and an ID that
 * reaches a log line, a response header and possibly a support ticket must not be able to carry a
 * newline (log injection), a control character (terminal escape) or an unbounded string (log
 * flooding). Eight to sixty-four characters of `[A-Za-z0-9._-]` is wide enough for a UUID, a
 * ULID and most tracing headers, and narrow enough to be safe.
 *
 * An invalid header does not fail the request; it is discarded and a fresh ID is generated, which
 * is the only behaviour that cannot be used to suppress correlation entirely.
 */
final readonly class RequestId
{
    private const PATTERN = '/^[A-Za-z0-9._-]{8,64}$/';

    private function __construct(
        public string $value,
    ) {
    }

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }

    public static function fromHeader(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return preg_match(self::PATTERN, $trimmed) === 1 ? new self($trimmed) : null;
    }

    /**
     * Adopt a validated header value, or generate one when it is absent or invalid.
     */
    public static function fromHeaderOrGenerate(?string $header): self
    {
        return self::fromHeader($header) ?? self::generate();
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
