<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Mail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Logging\Logger;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Core\Http\UnsafeDestination;
use QuestionAnswer\Core\Mail\SmtpConfig;
use QuestionAnswer\Core\Mail\SmtpConnector;
use QuestionAnswer\Core\Mail\SmtpConnection;
use QuestionAnswer\Core\Mail\SmtpFailure;
use QuestionAnswer\Core\Mail\SmtpTransport;
use QuestionAnswer\Core\Mail\StreamSmtpConnector;
use QuestionAnswer\Tests\Support\Mail\FakeSmtpConnection;
use QuestionAnswer\Tests\Support\Security\FakeSecretBox;

#[CoversClass(SmtpTransport::class)]
#[CoversClass(SmtpConfig::class)]
#[CoversClass(SmtpFailure::class)]
#[CoversClass(StreamSmtpConnector::class)]
final class SmtpTransportTest extends TestCase
{
    private const PUBLIC_ADDRESSES = ['93.184.216.34'];

    private FakeSecretBox $box;

    private string $envelope;

    protected function setUp(): void
    {
        $this->box = new FakeSecretBox();
        $this->envelope = $this->box->encrypt('mailbox-password', 'smtp:mailer@example.com');
    }

    private function config(string $encryption = SmtpConfig::ENCRYPTION_IMPLICIT, string $username = 'mailer@example.com', int $port = 465): SmtpConfig
    {
        return new SmtpConfig(
            host: 'smtp.example.com',
            port: $port,
            encryption: $encryption,
            username: $username,
            passwordEnvelope: $this->envelope,
            fromAddress: 'noreply@example.com',
            fromName: 'Q&A CMS',
        );
    }

    private function message(string $text = 'Use this link: https://example.com/reset'): EmailMessage
    {
        return new EmailMessage(
            to: 'alice@example.com',
            subject: 'Reset your password',
            textBody: $text,
            locale: 'en',
        );
    }

    /**
     * @param list<string> $replies
     * @param list<string> $hostAddresses
     */
    private function transport(
        array $replies,
        bool $secure = true,
        ?SmtpConfig $config = null,
        bool $startTlsSucceeds = true,
        array $hostAddresses = ['93.184.216.34'],
        ?Logger $logger = null,
    ): SmtpTransport {
        if ($hostAddresses === ['93.184.216.34']) {
            $hostAddresses = self::PUBLIC_ADDRESSES;
        }

        $connection = new FakeSmtpConnection($replies, $secure, $startTlsSucceeds);

        $connector = new class ($connection) implements SmtpConnector {
            /**
             * @var list<array{address: string, port: int, implicit: bool, peer: string}>
             */
            public array $calls = [];

            public function __construct(private readonly SmtpConnection $connection)
            {
            }

            public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection
            {
                $this->calls[] = ['address' => $address, 'port' => $port, 'implicit' => $implicitTls, 'peer' => $peerName];

                return $this->connection;
            }
        };

        return new SmtpTransport(
            $config ?? $this->config(),
            $this->box,
            $connector,
            new \QuestionAnswer\Core\Http\AddressGuard(),
            static fn (string $host): array => $hostAddresses,
            $logger,
        );
    }

    /**
     * @return list<string>
     */
    private function implicitReplies(bool $withAuth = true): array
    {
        $replies = ['220 smtp.example.com ESMTP', '250-smtp.example.com', '250-SIZE 10485760'];

        if ($withAuth) {
            $replies[] = '250-AUTH PLAIN LOGIN';
        }

        $replies[] = '250 OK';
        $replies[] = '235 2.7.0 Authentication successful';
        $replies[] = '250 2.1.0 Sender OK';
        $replies[] = '250 2.1.5 Recipient OK';
        $replies[] = '354 Start mail input';
        $replies[] = '250 2.0.0 Message accepted';

        return $replies;
    }

    public function testAnImplicitTlsMessageIsDelivered(): void
    {
        $transport = $this->transport($this->implicitReplies());

        $id = $transport->send($this->message());

        self::assertStringStartsWith('smtp-', $id);
        self::assertSame('smtp', $transport->name());
    }

    public function testTheSocketIsOpenedToTheCheckedAddressWithTheHostnameForVerification(): void
    {
        $connection = new FakeSmtpConnection($this->implicitReplies(), true);
        $connector = new class ($connection) implements SmtpConnector {
            /**
             * @var list<array{address: string, port: int, implicit: bool, peer: string}>
             */
            public array $calls = [];

            public function __construct(private readonly SmtpConnection $connection)
            {
            }

            public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection
            {
                $this->calls[] = ['address' => $address, 'port' => $port, 'implicit' => $implicitTls, 'peer' => $peerName];

                return $this->connection;
            }
        };

        $transport = new SmtpTransport(
            $this->config(),
            $this->box,
            $connector,
            new \QuestionAnswer\Core\Http\AddressGuard(),
            static fn (string $host): array => self::PUBLIC_ADDRESSES,
        );

        $transport->send($this->message());

        self::assertSame('93.184.216.34', $connector->calls[0]['address']);
        self::assertSame('smtp.example.com', $connector->calls[0]['peer']);
        self::assertTrue($connector->calls[0]['implicit']);
    }

    public function testStartTlsIsUsedAndCredentialsFollowIt(): void
    {
        $connection = new FakeSmtpConnection([
            '220 smtp.example.com ESMTP',
            '250-smtp.example.com',
            '250-STARTTLS',
            '250 OK',
            '220 2.0.0 Ready to start TLS',
            // After the upgrade the client says EHLO again.
            '250-smtp.example.com',
            '250 AUTH PLAIN',
            '235 2.7.0 Authentication successful',
            '250 2.1.0 Sender OK',
            '250 2.1.5 Recipient OK',
            '354 Start mail input',
            '250 2.0.0 Message accepted',
        ], secure: false);

        $connector = new class ($connection) implements SmtpConnector {
            public function __construct(private readonly SmtpConnection $connection)
            {
            }

            public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection
            {
                return $this->connection;
            }
        };

        $transport = new SmtpTransport(
            $this->config(SmtpConfig::ENCRYPTION_STARTTLS, port: 587),
            $this->box,
            $connector,
            new \QuestionAnswer\Core\Http\AddressGuard(),
            static fn (string $host): array => self::PUBLIC_ADDRESSES,
        );

        self::assertStringStartsWith('smtp-', $transport->send($this->message()));

        $startTlsIndex = null;
        $authIndex = null;

        foreach ($connection->written as $index => $line) {
            if (str_starts_with($line, 'STARTTLS')) {
                $startTlsIndex = $index;
            }

            if (str_starts_with($line, 'AUTH ')) {
                $authIndex = $index;
            }
        }

        self::assertNotNull($startTlsIndex, 'STARTTLS must be requested');
        self::assertNotNull($authIndex, 'the transport must authenticate');
        self::assertLessThan($authIndex, $startTlsIndex, 'STARTTLS is issued before AUTH');
    }

    public function testAServerWithoutStartTlsIsRefused(): void
    {
        $this->expectException(SmtpFailure::class);
        $this->expectExceptionMessage('does not offer STARTTLS');

        $this->transport(
            ['220 smtp.example.com ESMTP', '250-smtp.example.com', '250 8BITMIME'],
            secure: false,
            config: $this->config(SmtpConfig::ENCRYPTION_STARTTLS, port: 587),
        )->send($this->message());
    }

    public function testAFailedTlsHandshakeIsRefused(): void
    {
        $this->expectException(SmtpFailure::class);

        $this->transport(
            ['220 ready', '250-smtp.example.com', '250-STARTTLS', '250 OK', '220 go ahead'],
            secure: false,
            config: $this->config(SmtpConfig::ENCRYPTION_STARTTLS, port: 587),
            startTlsSucceeds: false,
        )->send($this->message());
    }

    public function testCredentialsAreNotSentOnAnUnencryptedChannel(): void
    {
        // Implicit TLS configured, but the connector reports an insecure channel: refuse before AUTH.
        $this->expectException(SmtpFailure::class);
        $this->expectExceptionMessage('not encrypted');

        $this->transport($this->implicitReplies(), secure: false)->send($this->message());
    }

    public function testAMetadataAddressIsRefused(): void
    {
        $this->expectException(UnsafeDestination::class);

        $this->transport($this->implicitReplies(), hostAddresses: ['169.254.169.254'])->send($this->message());
    }

    public function testAPrivateAddressIsRefused(): void
    {
        $this->expectException(UnsafeDestination::class);

        $this->transport($this->implicitReplies(), hostAddresses: ['10.0.0.5'])->send($this->message());
    }

    public function testASplitHorizonHostIsRefusedEntirely(): void
    {
        $this->expectException(UnsafeDestination::class);

        $this->transport($this->implicitReplies(), hostAddresses: ['93.184.216.34', '127.0.0.1'])->send($this->message());
    }

    public function testAnUnresolvableHostIsRefused(): void
    {
        $this->expectException(SmtpFailure::class);
        $this->expectExceptionMessage('could not be resolved');

        $this->transport($this->implicitReplies(), hostAddresses: [])->send($this->message());
    }

    public function testNoAuthenticationIsAttemptedWithoutAUsername(): void
    {
        $transport = $this->transport(
            [
                '220 smtp.example.com ESMTP', '250-smtp.example.com', '250 OK',
                '250 2.1.0 Sender OK', '250 2.1.5 Recipient OK', '354 Start mail input', '250 accepted',
            ],
            config: $this->config(username: ''),
        );

        $transport->send($this->message());

        self::expectNotToPerformAssertions();
    }

    public function testABodyLineStartingWithADotIsStuffed(): void
    {
        $connection = new FakeSmtpConnection($this->implicitReplies(), true);
        $connector = new class ($connection) implements SmtpConnector {
            public function __construct(private readonly SmtpConnection $connection)
            {
            }

            public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection
            {
                return $this->connection;
            }
        };

        $transport = new SmtpTransport(
            $this->config(),
            $this->box,
            $connector,
            new \QuestionAnswer\Core\Http\AddressGuard(),
            static fn (string $host): array => self::PUBLIC_ADDRESSES,
        );

        $transport->send($this->message(".hidden line\nnormal line"));

        $data = implode('', $connection->written);

        self::assertStringContainsString("\r\n..hidden line", $data);
    }

    public function testAFailureIsLoggedWithoutCredentials(): void
    {
        $logger = new class implements Logger {
            /**
             * @var list<array<string, mixed>>
             */
            public array $contexts = [];

            public function log(string $level, string $message, array $context = []): void
            {
                $this->contexts[] = $context;
            }

            public function info(string $message, array $context = []): void
            {
                $this->log('info', $message, $context);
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
        };

        try {
            $this->transport(['421 try later'], logger: $logger)->send($this->message());
            self::fail('expected failure');
        } catch (SmtpFailure) {
            self::assertCount(1, $logger->contexts);
            $encoded = json_encode($logger->contexts[0]);

            self::assertIsString($encoded);
            self::assertStringNotContainsString('mailbox-password', $encoded);
            self::assertStringNotContainsString('alice@example.com', $encoded);
            self::assertSame('smtp.example.com', $logger->contexts[0]['host'] ?? null);
        }
    }

    public function testPlaintextSmtpCannotBeConfigured(): void
    {
        $this->expectException(SmtpFailure::class);

        new SmtpConfig(
            host: 'smtp.example.com',
            port: 25,
            encryption: 'none',
            username: 'mailer@example.com',
            passwordEnvelope: 'x',
            fromAddress: 'noreply@example.com',
        );
    }

    public function testTheTlsContextVerifiesTheCertificateAndHostname(): void
    {
        $options = StreamSmtpConnector::contextOptions('smtp.example.com');

        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['verify_peer_name']);
        self::assertFalse($options['allow_self_signed']);
        self::assertSame('smtp.example.com', $options['peer_name']);
    }
}
