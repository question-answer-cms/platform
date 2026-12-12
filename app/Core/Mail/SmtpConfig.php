<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

/**
 * SMTP settings, as an administrator configures them.
 *
 * The password is stored as a SecretBox envelope, never as plaintext: configuration files end up in
 * backups, in support tickets and in repository history, and a mailbox password in any of those is a
 * breach.
 */
final readonly class SmtpConfig
{
    public const ENCRYPTION_IMPLICIT = 'implicit_tls';

    public const ENCRYPTION_STARTTLS = 'starttls';

    /**
     * @param string      $passwordEnvelope SecretBox ciphertext of the SMTP password.
     * @param string      $fromAddress      Envelope sender; must be a validated address.
     * @param string|null $fromName         Optional display name.
     *
     * @throws SmtpFailure When the settings cannot describe a working connection.
     */
    public function __construct(
        public string $host,
        public int $port,
        public string $encryption,
        public string $username,
        public string $passwordEnvelope,
        public string $fromAddress,
        public ?string $fromName = null,
        public int $timeoutSeconds = 20,
    ) {
        if ($host === '' || preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?)+$/', $host) !== 1) {
            throw SmtpFailure::because('the SMTP host is not a valid hostname');
        }

        if ($port < 1 || $port > 65535) {
            throw SmtpFailure::because('the SMTP port is out of range');
        }

        if (!in_array($encryption, [self::ENCRYPTION_IMPLICIT, self::ENCRYPTION_STARTTLS], true)) {
            // Plaintext SMTP is not an option this class offers, so no configuration can select it.
            throw SmtpFailure::because('only implicit TLS and STARTTLS are supported');
        }

        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw SmtpFailure::because('the envelope sender is not a valid address');
        }

        if ($timeoutSeconds < 1 || $timeoutSeconds > 120) {
            throw SmtpFailure::because('the SMTP timeout is out of range');
        }
    }

    public function implicitTls(): bool
    {
        return $this->encryption === self::ENCRYPTION_IMPLICIT;
    }
}
