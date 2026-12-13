<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

/**
 * Opens a connection to an SMTP host.
 *
 * Separate from the transport because the transport must be testable without a network, and because
 * the address is not the hostname: the SSRF guard resolves the name, validates every address, and this
 * connector dials the address that was checked.
 */
interface SmtpConnector
{
    /**
     * @param string $address   The validated IP address to dial.
     * @param int    $port      Port number.
     * @param bool   $implicitTls True for port-465 style TLS-from-first-byte.
     * @param string $peerName  Hostname to verify the certificate against.
     *
     * @throws SmtpFailure When the connection cannot be established.
     */
    public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection;
}
