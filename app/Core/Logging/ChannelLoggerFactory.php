<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Logging;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Contracts\Logging\Redactor;

/**
 * Routes log entries into named channels, one file each.
 *
 * The four channels exist because their audiences differ: an operator watching `security` should
 * not have to filter authentication failures out of application chatter, and a retention policy may
 * treat `audit` differently from `app`. The set is fixed and declared here rather than derived from
 * a filename, so a channel name can never become an arbitrary path — an unknown channel is an
 * exception, not a new file.
 *
 * Every channel shares one request ID and one redactor. Sharing the redactor is the point: a secret
 * registered anywhere is scrubbed everywhere, so nobody has to remember to register it per channel.
 */
final class ChannelLoggerFactory
{
    /**
     * @var list<string>
     */
    public const CHANNELS = ['app', 'security', 'audit', 'mail'];

    private readonly string $directory;

    /**
     * @param list<string>|null $channels Override the default channel set, for tests and extensions.
     */
    public function __construct(
        string $directory,
        private readonly Redactor $redactor,
        private RequestId $requestId,
        private readonly ?array $channels = null,
    ) {
        $this->directory = rtrim($directory, '/\\');
    }

    /**
     * @throws InvalidArgumentException When the channel is not declared.
     */
    public function channel(string $name): Logger
    {
        if (!in_array($name, $this->channels ?? self::CHANNELS, true)) {
            throw new InvalidArgumentException(sprintf(
                '"%s" is not a declared log channel; known channels are %s.',
                $name,
                implode(', ', $this->channels ?? self::CHANNELS)
            ));
        }

        return new JsonLinesLogger(
            $this->directory . DIRECTORY_SEPARATOR . $name . '.log',
            $this->requestId,
            $this->redactor,
            $name,
        );
    }

    /**
     * @return array<string, Logger>
     */
    public function all(): array
    {
        $loggers = [];

        foreach ($this->channels ?? self::CHANNELS as $name) {
            $loggers[$name] = $this->channel($name);
        }

        return $loggers;
    }

    public function withRequestId(RequestId $requestId): self
    {
        return new self($this->directory, $this->redactor, $requestId, $this->channels);
    }

    public function redactor(): Redactor
    {
        return $this->redactor;
    }

    public function directory(): string
    {
        return $this->directory;
    }
}
