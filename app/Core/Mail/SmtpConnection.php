<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

/**
 * A live SMTP conversation.
 *
 * The transport talks to this interface rather than to a socket so that the protocol — EHLO, STARTTLS,
 * AUTH, the envelope, dot-stuffing — can be tested against scripted server responses. The socket is an
 * adapter; the policy is the transport.
 */
interface SmtpConnection
{
    /**
     * Read one reply line. A multi-line reply's continuation lines each start with a hyphen and are
     * returned by successive calls.
     */
    public function readLine(): string;

    public function write(string $data): void;

    /**
     * Whether the channel is currently protected by TLS.
     *
     * The transport refuses to send credentials when this is false, which is the check that stops a
     * downgrade attack from harvesting a password.
     */
    public function isSecure(): bool;

    /**
     * Upgrade the channel with STARTTLS, verifying the server certificate against `$peerName`.
     *
     * @throws SmtpFailure When the upgrade fails or the certificate does not verify.
     */
    public function startTls(string $peerName): void;

    public function close(): void;
}
