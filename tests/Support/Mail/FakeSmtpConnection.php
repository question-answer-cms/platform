<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Mail;

use QuestionAnswer\Core\Mail\SmtpConnection;

/**
 * A scripted SMTP server: each read returns the next queued reply, each write is recorded.
 */
final class FakeSmtpConnection implements SmtpConnection
{
    /**
     * @var list<string>
     */
    private array $replies;

    /**
     * @var list<string>
     */
    public array $written = [];

    private bool $secure;

    /**
     * @param list<string> $replies
     */
    public function __construct(
        array $replies,
        bool $secure = false,
        private readonly bool $startTlsSucceeds = true,
    ) {
        $this->replies = $replies;
        $this->secure = $secure;
    }

    public function readLine(): string
    {
        if ($this->replies === []) {
            throw new \QuestionAnswer\Core\Mail\SmtpFailure('The SMTP conversation failed: the script ran out of replies');
        }

        return (string) array_shift($this->replies);
    }

    public function write(string $data): void
    {
        $this->written[] = $data;
    }

    public function isSecure(): bool
    {
        return $this->secure;
    }

    public function startTls(string $peerName): void
    {
        if (!$this->startTlsSucceeds) {
            throw new \QuestionAnswer\Core\Mail\SmtpFailure('The SMTP conversation failed: the TLS handshake failed');
        }

        $this->secure = true;
    }

    public function close(): void
    {
    }
}
