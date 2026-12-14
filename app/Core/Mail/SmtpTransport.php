<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

use Closure;
use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\MailTransport;
use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Core\Http\AddressGuard;

/**
 * Authenticated SMTP over TLS, with the host validated the same way an outbound HTTP request is.
 *
 * Four refusals carry the security:
 *
 * 1. **No plaintext mode exists.** The configuration can only choose implicit TLS or STARTTLS, so an
 *    operator cannot configure a downgrade.
 * 2. **A server that does not advertise STARTTLS is refused**, not continued without it. A server that
 *    offers STARTTLS and then fails the handshake is refused too.
 * 3. **Credentials are only sent on a secure channel.** `isSecure()` is checked immediately before
 *    AUTH, so a connection that lost its TLS does not receive a password.
 * 4. **The host is resolved and every address checked** against `AddressGuard` before dialling, and the
 *    socket goes to the address that was checked. An SMTP host that resolves to the metadata service is
 *    refused even if it also resolves to a public address.
 *
 * The certificate is verified against the hostname, not the address, with `verify_peer` and
 * `verify_peer_name` both on — see `StreamSmtpConnector::contextOptions()`.
 */
final class SmtpTransport implements MailTransport
{
    private readonly Closure $resolver;

    /**
     * @param Closure(string): list<string>|null $resolver Host to addresses; defaults to DNS.
     */
    public function __construct(
        private readonly SmtpConfig $config,
        private readonly SecretBox $box,
        private readonly SmtpConnector $connector = new StreamSmtpConnector(),
        private readonly AddressGuard $guard = new AddressGuard(),
        ?Closure $resolver = null,
        private readonly ?Logger $logger = null,
        private readonly ?DkimSigner $dkim = null,
    ) {
        $this->resolver = $resolver ?? static function (string $host): array {
            $addresses = [];

            $ipv4 = @gethostbynamel($host);

            if (is_array($ipv4)) {
                $addresses = $ipv4;
            }

            $records = @dns_get_record($host, DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }

            return array_values(array_unique($addresses));
        };
    }

    public function name(): string
    {
        return 'smtp';
    }

    public function send(EmailMessage $message): string
    {
        $address = $this->validatedAddress();

        $connection = $this->connector->connect(
            $address,
            $this->config->port,
            $this->config->implicitTls(),
            $this->config->host,
            $this->config->timeoutSeconds,
        );

        try {
            return $this->converse($connection, $message);
        } catch (SmtpFailure $failure) {
            // Host and port only: a failure record must never contain the credential or the body.
            $this->logger?->error('smtp delivery failed', [
                'host' => $this->config->host,
                'port' => $this->config->port,
                'transport' => 'smtp',
            ]);

            throw $failure;
        } finally {
            $connection->close();
        }
    }

    private function converse(SmtpConnection $connection, EmailMessage $message): string
    {
        $this->expect($connection, [220], 'greeting');

        $capabilities = $this->greet($connection);

        if (!$this->config->implicitTls()) {
            if (!isset($capabilities['STARTTLS'])) {
                // Refusing is the whole point: continuing would send the password in the clear.
                throw SmtpFailure::because('the server does not offer STARTTLS and plaintext is not permitted');
            }

            $connection->write("STARTTLS
");
            $this->expect($connection, [220], 'STARTTLS');
            $connection->startTls($this->config->host);

            if (!$connection->isSecure()) {
                throw SmtpFailure::because('the server did not establish TLS');
            }

            $capabilities = $this->greet($connection);
        }

        if (!$connection->isSecure()) {
            throw SmtpFailure::because('the channel is not encrypted');
        }

        $this->authenticate($connection, $capabilities);
        $this->envelope($connection, $message);

        return 'smtp-' . bin2hex(random_bytes(8));
    }

    /**
     * @return array<string, true> Capabilities advertised by EHLO.
     */
    private function greet(SmtpConnection $connection): array
    {
        $connection->write('EHLO ' . $this->clientName() . "\r\n");
        $lines = $this->readMultiLine($connection);
        $code = (int) substr($lines[0], 0, 3);

        if ($code === 250) {
            $capabilities = [];

            foreach ($lines as $line) {
                $body = trim(strlen($line) > 4 ? substr($line, 4) : '');
                $name = strtoupper(explode(' ', $body)[0]);

                if ($name !== '') {
                    $capabilities[$name] = true;
                }
            }

            return $capabilities;
        }

        if ($code === 500 || $code === 502) {
            // Old server: EHLO unsupported, but it still has to offer TLS after HELO for us to talk.
            $connection->write('HELO ' . $this->clientName() . "\r\n");
            $this->expect($connection, [250], 'HELO');

            return [];
        }

        throw SmtpFailure::because('EHLO was refused with status ' . $code);
    }

    /**
     * @param array<string, true> $capabilities
     */
    private function authenticate(SmtpConnection $connection, array $capabilities): void
    {
        if ($this->config->username === '') {
            return;
        }

        if (!$connection->isSecure()) {
            throw SmtpFailure::because('refusing to send credentials over an unencrypted channel');
        }

        if (!isset($capabilities['AUTH'])) {
            throw SmtpFailure::because('the server does not offer authentication');
        }

        $password = $this->box->decrypt($this->config->passwordEnvelope, 'smtp:' . $this->config->username);
        $payload = base64_encode("\0" . $this->config->username . "\0" . $password);

        $connection->write('AUTH PLAIN ' . $payload . "\r\n");
        $this->expect($connection, [235], 'authentication');
    }

    private function envelope(SmtpConnection $connection, EmailMessage $message): void
    {
        $from = $this->config->fromAddress;

        $connection->write('MAIL FROM:<' . $from . ">\r\n");
        $this->expect($connection, [250], 'MAIL FROM');

        $connection->write('RCPT TO:<' . $message->to . ">\r\n");
        $this->expect($connection, [250, 251], 'RCPT TO');

        $connection->write("DATA\r\n");
        $this->expect($connection, [354], 'DATA');

        $connection->write($this->payload($message));
        $this->expect($connection, [250], 'message body');
    }

    private function payload(EmailMessage $message): string
    {
        $headers = [
            'From: ' . $this->fromHeader(),
            'To: ' . $this->headerValue($message->toName, $message->to),
            'Subject: ' . $this->encodeHeader($message->subject),
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $this->config->host . '>',
            'MIME-Version: 1.0',
        ];

        if ($message->replyTo !== null) {
            $headers[] = 'Reply-To: ' . $message->replyTo;
        }

        foreach ($message->headers as $name => $value) {
            $headers[] = $name . ': ' . $this->encodeHeader($value);
        }

        if ($message->htmlBody === null) {
            $headers[] = 'Content-Type: text/plain; charset=utf-8';
            $headers[] = 'Content-Transfer-Encoding: 8bit';
            $body = $message->textBody;
        } else {
            $boundary = 'qa-' . bin2hex(random_bytes(8));

            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';

            $body = '--' . $boundary . "\r\n"
                . "Content-Type: text/plain; charset=utf-8\r\n\r\n"
                . $message->textBody . "\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/html; charset=utf-8\r\n\r\n"
                . $message->htmlBody . "\r\n"
                . '--' . $boundary . "--\r\n";
        }

        if ($this->dkim !== null) {
            // The signature covers the final headers and body, so it is computed here rather than
            // passed in through EmailMessage (whose header allow-list has no DKIM-Signature).
            $headers[] = $this->dkim->sign($headers, $body);
        }

        $data = implode("\r\n", $headers) . "\r\n\r\n" . $this->dotStuff($body);

        return $data . "\r\n.\r\n";
    }

    private function fromHeader(): string
    {
        return $this->headerValue($this->config->fromName, $this->config->fromAddress);
    }

    private function headerValue(?string $name, string $address): string
    {
        if ($name === null || $name === '') {
            return $address;
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $name) . '" <' . $address . '>';
    }

    /**
     * RFC 2047 encoded-word for a header containing non-ASCII characters.
     */
    private function encodeHeader(string $value): string
    {
        // Control characters cannot appear in a header at all; the message object rejects them, and
        // this is the second gate.
        if (preg_match('/[\r\n\0]/', $value) === 1) {
            throw SmtpFailure::because('a header contains a line break');
        }

        if (preg_match('/[^\x20-\x7E]/', $value) !== 1) {
            return $value;
        }

        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /**
     * A line that is exactly "." ends the DATA section, so a body line starting with "." must be
     * doubled.
     */
    private function dotStuff(string $body): string
    {
        $normalised = str_replace(["\r\n", "\r"], "\n", $body);

        $lines = explode("\n", $normalised);

        foreach ($lines as $index => $line) {
            if (str_starts_with($line, '.')) {
                $lines[$index] = '.' . $line;
            }
        }

        return implode("\r\n", $lines);
    }

    /**
     * @param list<int> $expected
     */
    private function expect(SmtpConnection $connection, array $expected, string $stage): string
    {
        $line = $connection->readLine();
        $code = (int) substr($line, 0, 3);

        if (!in_array($code, $expected, true)) {
            throw SmtpFailure::because($stage . ' was refused with status ' . $code);
        }

        return $line;
    }

    /**
     * @return list<string>
     */
    private function readMultiLine(SmtpConnection $connection): array
    {
        $lines = [trim($connection->readLine())];

        while (strlen($lines[count($lines) - 1]) > 3 && $lines[count($lines) - 1][3] === '-') {
            $lines[] = trim($connection->readLine());
        }

        return $lines;
    }

    private function validatedAddress(): string
    {
        $addresses = ($this->resolver)($this->config->host);

        if ($addresses === []) {
            throw SmtpFailure::because('the SMTP host could not be resolved');
        }

        foreach ($addresses as $address) {
            // Refuse the host entirely if any answer is private, so a split-horizon record cannot
            // smuggle the connection to an internal address.
            $this->guard->assertPublic($address, $this->config->host);
        }

        return $addresses[0];
    }

    private function clientName(): string
    {
        return 'localhost';
    }
}
