<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

/**
 * A stream-backed SMTP connection.
 *
 * `startTls()` runs the handshake with the same strict options the initial connection used: a
 * certificate failure is an `SmtpFailure`, never a silent fallback to plaintext.
 */
final class StreamSmtpConnection implements SmtpConnection
{
    /**
     * @param resource $socket
     */
    public function __construct(
        private mixed $socket,
        private bool $secure,
    ) {
    }

    public function readLine(): string
    {
        $line = @fgets($this->socket, 4096);

        if ($line === false) {
            throw SmtpFailure::because('the connection closed unexpectedly');
        }

        return rtrim($line, "\r\n");
    }

    public function write(string $data): void
    {
        if (@fwrite($this->socket, $data) === false) {
            throw SmtpFailure::because('the connection could not be written to');
        }
    }

    public function isSecure(): bool
    {
        return $this->secure;
    }

    public function startTls(string $peerName): void
    {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

        if (@stream_socket_enable_crypto($this->socket, true, $method) !== true) {
            throw SmtpFailure::because('the TLS handshake failed');
        }

        $this->secure = true;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
    }
}
