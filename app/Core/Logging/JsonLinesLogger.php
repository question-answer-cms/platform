<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Contracts\Logging\Redactor;
use stdClass;

/**
 * A JSON-lines logger: one JSON object per line, under `storage/logs`.
 *
 * JSON lines rather than a formatted text log because every entry already carries structured
 * context, and a log that has to be parsed with a regular expression before it can be queried is a
 * log nobody queries. One line per entry also means `tail` works and a truncated file loses one
 * entry rather than corrupting a document.
 *
 * **Every entry carries the request ID**, including entries written before a request exists (a CLI
 * run, a cron batch), where a generated ID still groups the run's lines together.
 *
 * Two deliberate choices:
 *
 * - **An unknown level throws.** PSR-3 requires it, and it turns a typo like `warn` into a failure
 *   at the call site rather than a line no log filter will ever match.
 * - **A failed write is swallowed.** Logging must never take down the request it observes; losing a
 *   line is bad, losing the response is worse. The same reasoning as the error handler's logging.
 */
final class JsonLinesLogger implements Logger
{
    private const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public function __construct(
        private readonly string $path,
        private readonly RequestId $requestId,
        private readonly ?Redactor $redactor = null,
        private readonly string $channel = 'app',
    ) {
    }

    public function withRequestId(RequestId $requestId): self
    {
        return new self($this->path, $requestId, $this->redactor, $this->channel);
    }

    public function withChannel(string $channel): self
    {
        return new self($this->path, $this->requestId, $this->redactor, $channel);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $normalized = strtolower($level);

        if (!in_array($normalized, self::LEVELS, true)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a PSR-3 log level.', $level));
        }

        if ($this->redactor !== null) {
            $message = $this->redactor->redactString($message);
            $context = $this->redactor->redactContext($context);
        }

        try {
            $line = json_encode([
                'time' => $this->timestamp(),
                'level' => $normalized,
                'channel' => $this->channel,
                'message' => $message,
                'request_id' => $this->requestId->value,
                // An empty context is an object, not an array, so every line has the same shape.
                'context' => $context === [] ? new stdClass() : $context,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        } catch (JsonException) {
            // A context holding a resource or an invalid UTF-8 string cannot be encoded. Writing a
            // partial line would corrupt the file, so the entry is dropped rather than malformed.
            return;
        }

        $this->ensureDirectory();

        // A logger must never fail the request it is observing.
        @file_put_contents($this->path, $line, FILE_APPEND | LOCK_EX);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function notice(string $message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function alert(string $message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function emergency(string $message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function path(): string
    {
        return $this->path;
    }

    public function requestId(): RequestId
    {
        return $this->requestId;
    }

    private function timestamp(): string
    {
        // The "@" constructor accepts fractional seconds and never returns false, unlike
        // createFromFormat(), which PHPStan rightly treats as a union.
        return (new DateTimeImmutable(sprintf('@%.6F', microtime(true))))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    private function ensureDirectory(): void
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
    }
}
