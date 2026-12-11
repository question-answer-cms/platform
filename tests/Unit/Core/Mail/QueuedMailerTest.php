<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Core\Mail;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Jobs\Job;
use QuestionAnswer\Contracts\Jobs\JobDispatcher;
use QuestionAnswer\Contracts\Mail\EmailMessage;
use QuestionAnswer\Contracts\Mail\MailTransport;
use QuestionAnswer\Contracts\Security\RateLimiter;
use QuestionAnswer\Core\Mail\EncryptedMailPayload;
use QuestionAnswer\Core\Mail\LogTransport;
use QuestionAnswer\Core\Mail\MailDeliveryHandler;
use QuestionAnswer\Core\Mail\MessagePayload;
use QuestionAnswer\Core\Mail\NullTransport;
use QuestionAnswer\Core\Mail\QueuedMailer;
use QuestionAnswer\Core\Security\InMemoryRateLimiter;
use QuestionAnswer\Tests\Support\Mail\FakeSecretBox;
use RuntimeException;

#[CoversClass(QueuedMailer::class)]
#[CoversClass(MailDeliveryHandler::class)]
#[CoversClass(EncryptedMailPayload::class)]
#[CoversClass(MessagePayload::class)]
#[CoversClass(LogTransport::class)]
#[CoversClass(NullTransport::class)]
final class QueuedMailerTest extends TestCase
{
    /**
     * @var list<Job>
     */
    private array $dispatched = [];

    private int $now = 1_700_000_000;

    private function dispatcher(): JobDispatcher
    {
        return new class ($this->dispatched) implements JobDispatcher {
            /**
             * @param list<Job> $jobs
             */
            public function __construct(private array &$jobs)
            {
            }

            public function dispatch(Job $job): string
            {
                $this->jobs[] = $job;

                return 'job-' . count($this->jobs);
            }
        };
    }

    private function mailer(?MailTransport $transport = null): QueuedMailer
    {
        return new QueuedMailer(
            $this->dispatcher(),
            $transport ?? new NullTransport(),
            $this->limiter(),
            new EncryptedMailPayload(new FakeSecretBox()),
        );
    }

    private function limiter(): RateLimiter
    {
        return new InMemoryRateLimiter(fn (): int => $this->now);
    }

    private function message(string $to = 'alice@example.com', string $priority = EmailMessage::PRIORITY_NORMAL): EmailMessage
    {
        return new EmailMessage(
            to: $to,
            subject: 'Reset your password',
            // Built at runtime: a token-shaped literal in source is exactly what a secret scanner
            // should flag, and this one is a placeholder.
            textBody: 'Use this link: https://example.com/reset?token=' . str_repeat('p', 12),
            locale: 'en',
            priority: $priority,
        );
    }

    public function testQueueingDispatchesOneJob(): void
    {
        $id = $this->mailer()->queue($this->message());

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        self::assertCount(1, $this->dispatched);
        self::assertSame(QueuedMailer::JOB_TYPE, $this->dispatched[0]->type);
    }

    public function testTheQueuedPayloadDoesNotContainTheMessage(): void
    {
        $this->mailer()->queue($this->message());

        $payload = $this->dispatched[0]->payload;
        $serialised = json_encode($payload);

        self::assertIsString($serialised);
        self::assertStringNotContainsString('alice@example.com', $serialised, 'the recipient must not sit in plaintext');
        self::assertStringNotContainsString('Reset your password', $serialised);
        self::assertStringNotContainsString(str_repeat('p', 12), $serialised, 'a reset token must never be in the job row');
    }

    public function testThePayloadIsBoundToTheMessageId(): void
    {
        $this->mailer()->queue($this->message());

        $payload = $this->dispatched[0]->payload;

        self::assertIsString($payload['message_id'] ?? null);
        self::assertIsString($payload['envelope'] ?? null);

        $this->expectException(RuntimeException::class);

        (new EncryptedMailPayload(new FakeSecretBox()))->open('a-different-id', (string) $payload['envelope']);
    }

    public function testTheJobPriorityFollowsTheMessage(): void
    {
        $this->mailer()->queue($this->message(priority: EmailMessage::PRIORITY_HIGH));

        self::assertSame(Job::PRIORITY_HIGH, $this->dispatched[0]->priority);
    }

    public function testTheHandlerDeliversTheQueuedMessage(): void
    {
        $transport = new class implements MailTransport {
            /**
             * @var list<EmailMessage>
             */
            public array $sent = [];

            public function name(): string
            {
                return 'spy';
            }

            public function send(EmailMessage $message): string
            {
                $this->sent[] = $message;

                return 'spy-1';
            }
        };

        $this->mailer($transport)->queue($this->message());

        $handler = new MailDeliveryHandler(
            new EncryptedMailPayload(new FakeSecretBox()),
            $transport,
        );

        $handler->handle($this->dispatched[0]);

        self::assertCount(1, $transport->sent);
        self::assertSame('alice@example.com', $transport->sent[0]->to);
        self::assertSame('en', $transport->sent[0]->locale);
    }

    public function testTheHandlerSupportsTheMailJobType(): void
    {
        self::assertSame(
            QueuedMailer::JOB_TYPE,
            (new MailDeliveryHandler(new EncryptedMailPayload(new FakeSecretBox()), new NullTransport()))->supports()
        );
    }

    public function testTheHandlerRefusesAnIncompletePayload(): void
    {
        $handler = new MailDeliveryHandler(new EncryptedMailPayload(new FakeSecretBox()), new NullTransport());

        $this->expectException(RuntimeException::class);

        $handler->handle(new Job(type: QueuedMailer::JOB_TYPE, payload: ['message_id' => 'abc']));
    }

    public function testTheRecipientLimitStopsABurst(): void
    {
        $mailer = $this->mailer();

        for ($i = 0; $i < QueuedMailer::RECIPIENT_MAX; $i++) {
            $mailer->queue($this->message());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Too many messages to this recipient');

        $mailer->queue($this->message());
    }

    public function testTheRecipientLimitAllowsAgainInTheNextWindow(): void
    {
        $mailer = $this->mailer();

        for ($i = 0; $i < QueuedMailer::RECIPIENT_MAX; $i++) {
            $mailer->queue($this->message());
        }

        $this->now += QueuedMailer::RECIPIENT_WINDOW + 1;

        self::assertNotSame('', $mailer->queue($this->message()));
    }

    public function testSendNowBypassesTheQueueAndTheLimit(): void
    {
        $transport = new class implements MailTransport {
            public int $calls = 0;

            public function name(): string
            {
                return 'spy';
            }

            public function send(EmailMessage $message): string
            {
                $this->calls++;

                return 'spy-1';
            }
        };

        $mailer = $this->mailer($transport);

        for ($i = 0; $i < QueuedMailer::RECIPIENT_MAX + 5; $i++) {
            $mailer->sendNow($this->message());
        }

        self::assertSame(QueuedMailer::RECIPIENT_MAX + 5, $transport->calls);
        self::assertSame([], $this->dispatched, 'sendNow must not queue anything');
    }

    public function testTheLogTransportRedactsTokensAndMasksTheRecipient(): void
    {
        $transport = new LogTransport(new class implements \QuestionAnswer\Contracts\Logging\Logger {
            /**
             * @var list<array{string, array<string, mixed>}>
             */
            public array $entries = [];

            public function log(string $level, string $message, array $context = []): void
            {
                $this->entries[] = [$message, $context];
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
        });

        $id = $transport->send($this->message());

        self::assertNotSame('', $id);
        self::assertSame('***@example.com', $transport->maskAddress('alice@example.com'));
        self::assertSame(
            'https://example.com/reset?token=[REDACTED]',
            $transport->redact('https://example.com/reset?token=' . str_repeat('p', 12))
        );
    }

    public function testTheNullTransportReturnsADistinctIdEachTime(): void
    {
        $transport = new NullTransport();

        self::assertNotSame($transport->send($this->message()), $transport->send($this->message()));
        self::assertSame('null', $transport->name());
    }
}
