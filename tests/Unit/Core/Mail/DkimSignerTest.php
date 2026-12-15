<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Mail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Core\Mail\DkimSigner;
use QuestionAnswer\Core\Mail\SmtpConfig;
use QuestionAnswer\Core\Mail\SmtpConnection;
use QuestionAnswer\Core\Mail\SmtpConnector;
use QuestionAnswer\Core\Mail\SmtpTransport;
use QuestionAnswer\Tests\Support\Mail\DkimKeyFactory;
use QuestionAnswer\Tests\Support\Mail\FakeSmtpConnection;
use QuestionAnswer\Tests\Support\Security\FakeSecretBox;

#[CoversClass(DkimSigner::class)]
final class DkimSignerTest extends TestCase
{
    private FakeSecretBox $box;

    private string $privatePem;

    private string $publicPem;

    private string $envelope;

    protected function setUp(): void
    {
        $keys = DkimKeyFactory::rsa();
        $this->privatePem = $keys['private'];
        $this->publicPem = $keys['public'];
        $this->box = new FakeSecretBox();
        $this->envelope = $this->box->encrypt($this->privatePem, 'dkim:mail:example.com');
    }

    private function signer(string $domain = 'example.com', string $selector = 'mail', string $algorithm = DkimSigner::RSA): DkimSigner
    {
        return new DkimSigner($this->box, $domain, $selector, $this->envelope, $algorithm);
    }

    public function testTheDnsRecordCarriesThePublicKey(): void
    {
        $record = $this->signer()->dnsRecord();

        self::assertStringStartsWith('v=DKIM1; k=rsa; p=', $record);
        self::assertStringContainsString('p=', $record);
        self::assertGreaterThan(50, strlen($record));
    }

    public function testTheSignatureHeaderCarriesTheExpectedTags(): void
    {
        $headers = [
            'From: noreply@example.com',
            'To: alice@example.com',
            'Subject: Reset your password',
            'Date: Tue, 15 Dec 2026 00:00:00 +0000',
            'Message-ID: <abc@example.com>',
        ];

        $signature = $this->signer()->sign($headers, "Hello\r\n\r\nBody");

        self::assertStringStartsWith('DKIM-Signature: v=1; a=rsa-sha256;', $signature);
        self::assertStringContainsString('d=example.com', $signature);
        self::assertStringContainsString('s=mail', $signature);
        self::assertStringContainsString('bh=', $signature);
        self::assertStringContainsString('h=From:To:Subject:Date:Message-ID', $signature);
        self::assertStringContainsString('; b=', $signature);
    }

    public function testTheSignatureVerifiesAgainstThePublicKey(): void
    {
        $headers = [
            'From: noreply@example.com',
            'To: alice@example.com',
            'Subject: Reset your password',
            'Date: Tue, 15 Dec 2026 00:00:00 +0000',
            'Message-ID: <abc@example.com>',
        ];

        $signature = $this->signer()->sign($headers, "Hello\r\n\r\nBody");

        // Reconstruct the data the verifier signed: relaxed-canonicalized selected headers, then the
        // DKIM-Signature header with an empty b= value.
        $data = '';

        foreach ($headers as $line) {
            $data .= $this->relaxed($line) . "\r\n";
        }

        $withoutSignature = substr($signature, strlen('DKIM-Signature: '));
        $withoutSignature = substr($withoutSignature, 0, (int) strpos($withoutSignature, '; b=') + 4);

        $data .= $this->relaxed('DKIM-Signature: ' . $withoutSignature) . "\r\n";

        $signatureBytes = base64_decode(substr($signature, (int) strrpos($signature, '; b=') + 4), true);

        self::assertIsString($signatureBytes);
        self::assertSame(1, openssl_verify($data, $signatureBytes, $this->publicPem, OPENSSL_ALGO_SHA256));
    }

    public function testATamperedBodyChangesTheHash(): void
    {
        $headers = ['From: noreply@example.com', 'To: alice@example.com', 'Subject: Hi', 'Date: now', 'Message-ID: <x>'];

        $first = $this->signer()->sign($headers, 'First body');
        $second = $this->signer()->sign($headers, 'Second body');

        preg_match('/bh=([^;]+)/', $first, $firstHash);
        preg_match('/bh=([^;]+)/', $second, $secondHash);

        self::assertNotSame($firstHash[1] ?? '', $secondHash[1] ?? '');
    }

    public function testAnEnvelopeBoundToAnotherDomainCannotBeOpened(): void
    {
        $stranger = new DkimSigner($this->box, 'other.example', 'mail', $this->envelope);

        $this->expectException(\RuntimeException::class);

        $stranger->dnsRecord();
    }

    public function testAnInvalidDomainIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        new DkimSigner($this->box, 'not a domain', 'mail', $this->envelope);
    }

    public function testAnInvalidSelectorIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        new DkimSigner($this->box, 'example.com', '../evil', $this->envelope);
    }

    public function testAnUnsupportedAlgorithmIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        new DkimSigner($this->box, 'example.com', 'mail', $this->envelope, 'sha1');
    }

    public function testTheSmtpTransportWritesTheSignatureHeader(): void
    {
        $connection = new FakeSmtpConnection([
            '220 smtp.example.com ESMTP', '250-smtp.example.com', '250 AUTH PLAIN',
            '235 authenticated', '250 sender ok', '250 recipient ok', '354 go', '250 accepted',
        ], true);

        $connector = new class ($connection) implements SmtpConnector {
            public function __construct(private readonly SmtpConnection $connection)
            {
            }

            public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection
            {
                return $this->connection;
            }
        };

        $config = new SmtpConfig(
            host: 'smtp.example.com',
            port: 465,
            encryption: SmtpConfig::ENCRYPTION_IMPLICIT,
            username: 'mailer',
            passwordEnvelope: $this->box->encrypt('pw', 'smtp:mailer'),
            fromAddress: 'noreply@example.com',
        );

        $transport = new SmtpTransport(
            $config,
            $this->box,
            $connector,
            new \QuestionAnswer\Core\Http\AddressGuard(),
            static fn (string $host): array => ['93.184.216.34'],
            null,
            $this->signer(),
        );

        $transport->send(new EmailMessage(
            to: 'alice@example.com',
            subject: 'Hello',
            textBody: 'Body text',
        ));

        $data = implode('', $connection->written);

        self::assertStringContainsString('DKIM-Signature: v=1; a=rsa-sha256;', $data);
        self::assertStringContainsString("\r\n.\r\n", $data);
    }

    private function relaxed(string $line): string
    {
        $position = strpos($line, ':');

        if ($position === false) {
            return trim($line);
        }

        $name = strtolower(substr($line, 0, $position));
        $value = preg_replace('/\s+/', ' ', substr($line, $position + 1)) ?? '';

        return $name . ':' . trim($value);
    }
}
