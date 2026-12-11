<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

/**
 * Whether this request may be profiled and show a toolbar.
 *
 * Two conditions, and **both** must hold: the configuration enables debug, and the installation is
 * not production. The second is not a hint — it is a hard interlock, because the toolbar exposes
 * query text, timings and memory to whoever loads the page, and a production install with debug
 * left on is one of the most common ways a staging setting becomes a public data leak.
 *
 * Turning it on in production therefore requires changing **two** things: the debug flag and the
 * environment, and the environment is normally a deploy-time value. That is the "configuration
 * change" the requirement asks for, and it cannot happen from a request.
 */
final class DebugMode
{
    public const PRODUCTION = 'production';

    public function __construct(
        private readonly bool $configured,
        private readonly string $environment,
    ) {
    }

    public static function resolve(bool $configured, string $environment): self
    {
        return new self($configured, $environment);
    }

    public function isEnabled(): bool
    {
        return $this->configured && !$this->isProduction();
    }

    public function isProduction(): bool
    {
        return strtolower(trim($this->environment)) === self::PRODUCTION;
    }

    /**
     * Why the toolbar is off, for the operator's log — never for the response.
     */
    public function reason(): ?string
    {
        if ($this->isProduction()) {
            return 'refused in production even when debug is configured';
        }

        return $this->configured ? null : 'debug is not configured';
    }
}
