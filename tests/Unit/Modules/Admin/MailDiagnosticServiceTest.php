<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Modules\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Auth\Actor;
use QuestionAnswer\Core\Security\AuthorizationDenied;
use QuestionAnswer\Modules\Admin\MailDeadLetters;
use QuestionAnswer\Modules\Admin\MailDiagnosticService;
use QuestionAnswer\Tests\Support\Content\RecordingAuthorizer;
use QuestionAnswer\Tests\Support\Mail\RecordingMailer;

#[CoversClass(MailDiagnosticService::class)]
#[CoversClass(MailDeadLetters::class)]
final class MailDiagnosticServiceTest extends TestCase
{
    private const NOW = 1_700_000_000;

    private RecordingMailer $mailer;

    protected function setUp(): void
    {
        $this->mailer = new RecordingMailer();
    }

    /**
     * @param list<string> $allowed
     */
    private function service(array $allowed = ['admin.mail.test']): MailDiagnosticService
    {
        return new MailDiagnosticService($this->mailer, new RecordingAuthorizer($allowed));
    }

    private function actor(?int $sudoUntil = self::NOW + 60): Actor
    {
        return new Actor(
            userId: '1',
            state: Actor::STATE_AUTHENTICATED,
            roles: ['admin'],
            sudoUntil: $sudoUntil,
        );
    }

    public function testATestEmailRequiresStepUp(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Step-up verification');

        $this->service()->sendTestEmail($this->actor(sudoUntil: self::NOW - 1), 'ops@example.com', self::NOW);
    }

    public function testAnActorWithoutStepUpAtAllIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->service()->sendTestEmail($this->actor(sudoUntil: null), 'ops@example.com', self::NOW);
    }

    public function testATestEmailRequiresTheAbility(): void
    {
        $this->expectException(AuthorizationDenied::class);

        $this->service(allowed: [])->sendTestEmail($this->actor(), 'ops@example.com', self::NOW);
    }

    public function testTheEmailBodyCarriesNoCredentials(): void
    {
        $this->service()->sendTestEmail($this->actor(), 'ops@example.com', self::NOW);

        $body = $this->mailer->queued[0]->textBody;

        self::assertStringNotContainsString('password', strtolower($body));
        self::assertStringNotContainsString('token=', $body);
        self::assertStringContainsString('No account data, credentials or reset links', $body);
        self::assertSame('auto-generated', $this->mailer->queued[0]->headers['Auto-Submitted']);
    }

    public function testAnInvalidRecipientIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->service()->sendTestEmail($this->actor(), 'not-an-address', self::NOW);
    }

    public function testTheDiagnosticResultNamesOnlyTheTransportId(): void
    {
        $summary = $this->service()->describeResult('smtp-abc123');

        self::assertStringContainsString('smtp-abc123', $summary);
        self::assertStringNotContainsString('smtp.example.com', $summary);
    }

    public function testDeadLetterErrorsAreRedacted(): void
    {
        $deadLetters = new MailDeadLetters(new class implements \QuestionAnswer\Contracts\Database\Connection {
            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                return null;
            }

            public function execute(string $sql, array $params = []): int
            {
                return 0;
            }

            public function lastInsertId(): string
            {
                return '0';
            }
        });

        // Built at runtime: a token-shaped literal in source is what a secret scanner should flag.
        $redacted = $deadLetters->redact('Delivery failed: https://example.com/reset?token=' . str_repeat('a', 12) . ' for alice@example.com');

        self::assertStringNotContainsString(str_repeat('a', 12), $redacted);
        self::assertStringNotContainsString('alice@example.com', $redacted);
        self::assertStringContainsString('[REDACTED]', $redacted);
        self::assertStringContainsString('[address]', $redacted);
    }
}
