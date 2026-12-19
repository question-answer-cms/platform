<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use QuestionAnswer\Modules\Ai\AiBudgetExceededException;
use QuestionAnswer\Modules\Ai\AiBudgetPolicy;
use QuestionAnswer\Modules\Ai\AiCompletionRequest;
use QuestionAnswer\Modules\Ai\AiCompletionResponse;
use QuestionAnswer\Modules\Ai\AiMessage;
use QuestionAnswer\Modules\Ai\AiProvider;
use QuestionAnswer\Modules\Ai\AiProviderException;
use QuestionAnswer\Modules\Ai\AiUsage;
use QuestionAnswer\Modules\Ai\BudgetAndPrivacyAiProvider;
use QuestionAnswer\Modules\Ai\InMemoryAiUsageLedger;

/**
 * Positive and fail-closed negative tests for AI per-request/monthly token and cost caps,
 * timeout enforcement, and prompt PII/secret redaction (AI-002, SEC-E-03, SEC-J-01).
 */
final class CostLimitsAndPrivacyTest extends TestCase
{
    public function testPersonalDataAndSecretsAreRedactedBeforeSendingToProvider(): void
    {
        $capturedRequests = [];
        $inner = $this->createRecordingProvider(
            new AiCompletionResponse('Safe reply', 'openai-main', 'gpt-test', new AiUsage(20, 10, 30)),
            $capturedRequests,
        );

        $ledger = new InMemoryAiUsageLedger();
        $policy = new AiBudgetPolicy(
            maxTokensPerRequest: 2048,
            maxMonthlyTokens: 100000,
            maxRequestCostMicroUsd: 50000,
            maxMonthlyCostMicroUsd: 500000,
            timeoutSec: 10,
            redactPersonalData: true,
            redactSecrets: true,
        );

        $provider = new BudgetAndPrivacyAiProvider(
            inner: $inner,
            policy: $policy,
            ledger: $ledger,
            clock: static fn (): int => 1797638400, // 2026-12-19 UTC
        );

        $fakeBearer = 'Bearer ' . str_repeat('a', 24);
        $fakeBase64Key = 'base64:' . str_repeat('B', 24);
        $fakePem = "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----";

        $prompt = implode("\n", [
            'Contact alice@example.com or call +1-555-234-5678 from 192.168.1.42.',
            'Card 4111-2222-3333-4444 should never leave.',
            'Auth: ' . $fakeBearer,
            'Key: ' . $fakeBase64Key,
            'password=super_secret_demo_val',
            $fakePem,
        ]);

        $response = $provider->complete(new AiCompletionRequest(
            messages: [new AiMessage(AiMessage::ROLE_USER, $prompt)],
            maxTokens: 128,
            timeoutSec: 45, // Exceeds policy timeoutSec=10; must be clamped to 10.
        ));

        self::assertSame('Safe reply', $response->content);
        self::assertCount(1, $capturedRequests);

        $sent = $capturedRequests[0];
        $sentText = $sent->messages[0]->content;

        self::assertSame(10, $sent->timeoutSec);
        self::assertStringNotContainsString('alice@example.com', $sentText);
        self::assertStringNotContainsString('+1-555-234-5678', $sentText);
        self::assertStringNotContainsString('192.168.1.42', $sentText);
        self::assertStringNotContainsString('4111-2222-3333-4444', $sentText);
        self::assertStringNotContainsString(str_repeat('a', 24), $sentText);
        self::assertStringNotContainsString(str_repeat('B', 24), $sentText);
        self::assertStringNotContainsString('super_secret_demo_val', $sentText);
        self::assertStringNotContainsString('BEGIN PRIVATE KEY', $sentText);

        self::assertStringContainsString('[REDACTED_EMAIL]', $sentText);
        self::assertStringContainsString('[REDACTED_PHONE]', $sentText);
        self::assertStringContainsString('[REDACTED_IP]', $sentText);
        self::assertStringContainsString('[REDACTED_CARD]', $sentText);
        self::assertStringContainsString('[REDACTED_SECRET]', $sentText);
        self::assertStringContainsString('[REDACTED_PEM]', $sentText);

        self::assertSame(30, $ledger->monthlyTokens('2026-12'));
        self::assertGreaterThan(0, $ledger->monthlyCostMicroUsd('2026-12'));
    }

    public function testPerRequestTokenAndCostCapsRefuseRequestBeforeCallingProvider(): void
    {
        $capturedRequests = [];
        $inner = $this->createRecordingProvider(
            new AiCompletionResponse('Never reached', 'openai-main', 'gpt-test', new AiUsage(10, 10, 20)),
            $capturedRequests,
        );

        // 1. Per-request token cap refusal.
        $tokenCapped = new BudgetAndPrivacyAiProvider(
            inner: $inner,
            policy: new AiBudgetPolicy(maxTokensPerRequest: 100),
            ledger: new InMemoryAiUsageLedger(),
        );

        try {
            $tokenCapped->complete(new AiCompletionRequest(
                messages: [new AiMessage(AiMessage::ROLE_USER, 'Short question')],
                maxTokens: 150,
            ));
            self::fail('Request exceeding maxTokensPerRequest must be refused before sending.');
        } catch (AiBudgetExceededException $e) {
            self::assertSame(AiBudgetExceededException::REASON_REQUEST_TOKEN_CAP, $e->reasonCode);
        }

        // 2. Per-request cost cap refusal.
        $costCapped = new BudgetAndPrivacyAiProvider(
            inner: $inner,
            policy: new AiBudgetPolicy(
                maxTokensPerRequest: 2048,
                maxRequestCostMicroUsd: 100,
                costPer1kInputMicroUsd: 1000,
                costPer1kOutputMicroUsd: 2000,
            ),
            ledger: new InMemoryAiUsageLedger(),
        );

        try {
            $costCapped->complete(new AiCompletionRequest(
                messages: [new AiMessage(AiMessage::ROLE_USER, 'Generate a long answer')],
                maxTokens: 500,
            ));
            self::fail('Request exceeding maxRequestCostMicroUsd must be refused before sending.');
        } catch (AiBudgetExceededException $e) {
            self::assertSame(AiBudgetExceededException::REASON_REQUEST_COST_CAP, $e->reasonCode);
        }

        self::assertSame([], $capturedRequests);
    }

    public function testMonthlyTokenAndCostCapsRefuseOverBudgetRequestsAndResetNextMonth(): void
    {
        $capturedRequests = [];
        $inner = $this->createRecordingProvider(
            new AiCompletionResponse('Draft', 'openai-main', 'gpt-test', new AiUsage(100, 100, 200)),
            $capturedRequests,
        );

        $now = 1797638400; // 2026-12-19 UTC
        $ledger = new InMemoryAiUsageLedger();
        $policy = new AiBudgetPolicy(
            maxTokensPerRequest: 300,
            maxMonthlyTokens: 350,
            maxRequestCostMicroUsd: 10000,
            maxMonthlyCostMicroUsd: 10000,
            costPer1kInputMicroUsd: 500,
            costPer1kOutputMicroUsd: 1500,
        );

        $provider = new BudgetAndPrivacyAiProvider(
            inner: $inner,
            policy: $policy,
            ledger: $ledger,
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $request = new AiCompletionRequest(
            messages: [new AiMessage(AiMessage::ROLE_USER, 'First prompt')],
            maxTokens: 200,
        );

        // First call succeeds (200 tokens recorded in 2026-12).
        $provider->complete($request);
        self::assertCount(1, $capturedRequests);
        self::assertSame(200, $ledger->monthlyTokens('2026-12'));

        // Second call in 2026-12 would push estimated tokens over 350 -> refused BEFORE sending.
        try {
            $provider->complete($request);
            self::fail('Monthly token cap must refuse second request before calling provider.');
        } catch (AiBudgetExceededException $e) {
            self::assertSame(AiBudgetExceededException::REASON_MONTHLY_TOKEN_CAP, $e->reasonCode);
        }

        self::assertCount(1, $capturedRequests);

        // Advance clock into 2027-01 -> fresh monthly budget succeeds.
        $now = 1798848000; // 2027-01-02 UTC
        $provider->complete($request);
        self::assertCount(2, $capturedRequests);
        self::assertSame(200, $ledger->monthlyTokens('2027-01'));

        // Monthly cost cap refusal before calling provider.
        $costLedger = new InMemoryAiUsageLedger();
        $costLedger->record('2027-01', 100, 990);
        $monthlyCostProvider = new BudgetAndPrivacyAiProvider(
            inner: $inner,
            policy: new AiBudgetPolicy(
                maxTokensPerRequest: 500,
                maxMonthlyTokens: 100000,
                maxRequestCostMicroUsd: 1000,
                maxMonthlyCostMicroUsd: 1000,
                costPer1kInputMicroUsd: 1000,
                costPer1kOutputMicroUsd: 1000,
            ),
            ledger: $costLedger,
            clock: static fn (): int => 1798848000,
        );

        try {
            $monthlyCostProvider->complete($request);
            self::fail('Monthly cost cap must refuse request before calling provider.');
        } catch (AiBudgetExceededException $e) {
            self::assertSame(AiBudgetExceededException::REASON_MONTHLY_COST_CAP, $e->reasonCode);
        }

        self::assertCount(2, $capturedRequests);
    }

    public function testProviderTimeoutErrorDoesNotChargeUsageLedger(): void
    {
        $ledger = new InMemoryAiUsageLedger();
        $timeoutInner = new class () implements AiProvider {
            public function providerId(): string
            {
                return 'openai-main';
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function complete(AiCompletionRequest $request): AiCompletionResponse
            {
                throw AiProviderException::because(
                    AiProviderException::REASON_TRANSPORT_ERROR,
                    'Request timed out after ' . ($request->timeoutSec ?? 0) . 's.',
                );
            }
        };

        $provider = new BudgetAndPrivacyAiProvider(
            inner: $timeoutInner,
            policy: new AiBudgetPolicy(timeoutSec: 5),
            ledger: $ledger,
            clock: static fn (): int => 1797638400,
        );

        try {
            $provider->complete(new AiCompletionRequest(
                messages: [new AiMessage(AiMessage::ROLE_USER, 'Hello')],
                maxTokens: 64,
                timeoutSec: 30,
            ));
            self::fail('Upstream timeout exception must propagate.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_TRANSPORT_ERROR, $e->reasonCode);
            self::assertStringContainsString('5s', $e->getMessage());
        }

        self::assertSame(0, $ledger->monthlyTokens('2026-12'));
        self::assertSame(0, $ledger->monthlyCostMicroUsd('2026-12'));
    }

    /**
     * @param list<AiCompletionRequest> $capturedRequests
     */
    private function createRecordingProvider(AiCompletionResponse $response, array &$capturedRequests): AiProvider
    {
        return new class ($response, $capturedRequests) implements AiProvider {
            /**
             * @param list<AiCompletionRequest> $capturedRequests
             */
            public function __construct(
                private readonly AiCompletionResponse $response,
                private array &$capturedRequests,
            ) {
            }

            public function providerId(): string
            {
                return $this->response->providerId;
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function complete(AiCompletionRequest $request): AiCompletionResponse
            {
                $this->capturedRequests[] = $request;

                return $this->response;
            }
        };
    }
}
