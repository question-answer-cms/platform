<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Unit\Ai;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Http\Response;
use QuestionAnswer\Contracts\Security\SecretBox;
use QuestionAnswer\Modules\Ai\AiCompletionRequest;
use QuestionAnswer\Modules\Ai\AiGateway;
use QuestionAnswer\Modules\Ai\AiMessage;
use QuestionAnswer\Modules\Ai\AiProviderException;
use QuestionAnswer\Modules\Ai\AiProviderSettings;
use QuestionAnswer\Modules\Ai\OpenAiCompatibleProvider;
use RuntimeException;

/**
 * Positive and fail-closed negative tests for the optional AI provider contract,
 * SecretBox credential storage, and OpenAI-compatible HTTP adapter (AI-001, SEC-D-05, SEC-E-03, SEC-E-05, SEC-J-01).
 */
final class ProviderInterfaceAndSettingsTest extends TestCase
{
    public function testDisabledByDefaultRunsNoAiCodePathAndMakesZeroOutboundRequests(): void
    {
        $decryptCount = 0;
        $secretBox = $this->createSecretBox($decryptCount);
        $recordedCalls = [];
        $httpClient = $this->createHttpClient(new Response(200, '{}'), $recordedCalls);

        $defaultSettings = AiProviderSettings::disabled();
        self::assertFalse($defaultSettings->enabled);
        self::assertFalse($defaultSettings->isConfigured());

        $gateway = AiGateway::fromSettings($defaultSettings, $secretBox, $httpClient);
        self::assertFalse($gateway->isEnabled());
        self::assertSame('none', $gateway->providerId());

        $request = new AiCompletionRequest([
            new AiMessage(AiMessage::ROLE_USER, 'Draft a short answer.'),
        ]);

        try {
            $gateway->complete($request);
            self::fail('Disabled AI gateway must refuse completion requests.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_AI_DISABLED, $e->reasonCode);
        }

        // Configured credentials with enabled=false (the default of createWithApiKey) also make zero calls.
        $optOutSettings = AiProviderSettings::createWithApiKey(
            secretBox: $secretBox,
            providerId: 'openai-main',
            baseUrl: 'https://api.ai.example/v1',
            defaultModel: 'gpt-test',
            plainApiKey: str_repeat('a', 32),
        );
        self::assertFalse($optOutSettings->enabled);
        self::assertFalse($optOutSettings->isConfigured());

        $optOutGateway = AiGateway::fromSettings($optOutSettings, $secretBox, $httpClient);
        self::assertFalse($optOutGateway->isEnabled());

        try {
            $optOutGateway->complete($request);
            self::fail('Opted-out AI gateway must refuse completion requests.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_AI_DISABLED, $e->reasonCode);
        }

        self::assertSame(0, $decryptCount);
        self::assertSame([], $recordedCalls);
    }

    public function testOpenAiCompatibleAdapterUsesSecretBoxAndOutboundHttpClient(): void
    {
        $decryptCount = 0;
        $secretBox = $this->createSecretBox($decryptCount);
        $plainKey = 'test-placeholder-' . str_repeat('b', 16);

        $settings = AiProviderSettings::createWithApiKey(
            secretBox: $secretBox,
            providerId: 'openai-main',
            baseUrl: 'https://api.ai.example/v1/',
            defaultModel: 'gpt-4o-mini',
            plainApiKey: $plainKey,
            enabled: true,
            timeoutSec: 20,
            maxResponseBytes: 65536,
        );

        // Plaintext key is never stored in settings, safe array, or debugInfo.
        self::assertNotSame($plainKey, $settings->encryptedApiKey);
        self::assertStringNotContainsString($plainKey, $settings->encryptedApiKey);
        self::assertTrue($settings->toSafeArray()['has_api_key']);
        self::assertArrayNotHasKey('api_key', $settings->toSafeArray());
        self::assertSame('[REDACTED]', $settings->__debugInfo()['encryptedApiKey']);

        $responseBody = json_encode([
            'model' => 'gpt-4o-mini-2026',
            'choices' => [
                [
                    'message' => ['role' => 'assistant', 'content' => 'Draft answer content.'],
                    'finish_reason' => 'stop',
                ],
            ],
            'usage' => [
                'prompt_tokens' => 25,
                'completion_tokens' => 12,
                'total_tokens' => 37,
            ],
        ], JSON_THROW_ON_ERROR);

        $recordedCalls = [];
        $httpClient = $this->createHttpClient(new Response(200, $responseBody), $recordedCalls);
        $gateway = AiGateway::fromSettings($settings, $secretBox, $httpClient);

        self::assertTrue($gateway->isEnabled());
        self::assertSame('openai-main', $gateway->providerId());

        $result = $gateway->complete(new AiCompletionRequest(
            messages: [
                new AiMessage(AiMessage::ROLE_SYSTEM, 'You are a helpful editor.'),
                new AiMessage(AiMessage::ROLE_USER, 'Summarize this thread.'),
            ],
            maxTokens: 256,
            temperature: 0.1,
            locale: 'de',
            timeoutSec: 12,
        ));

        self::assertSame('Draft answer content.', $result->content);
        self::assertSame('openai-main', $result->providerId);
        self::assertSame('gpt-4o-mini-2026', $result->model);
        self::assertSame(25, $result->usage->promptTokens);
        self::assertSame(12, $result->usage->completionTokens);
        self::assertSame(37, $result->usage->totalTokens);
        self::assertSame('stop', $result->finishReason);

        self::assertSame(1, $decryptCount);
        self::assertCount(1, $recordedCalls);

        $call = $recordedCalls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://api.ai.example/v1/chat/completions', $call['url']);
        self::assertSame('Bearer ' . $plainKey, $call['headers']['Authorization'] ?? null);
        self::assertSame(12, $call['timeoutSec']);
        self::assertSame(65536, $call['maxBodyBytes']);
        // API key must never appear in the prompt body sent to the model.
        self::assertStringNotContainsString($plainKey, $call['body']);
    }

    public function testTamperedSecretOrMismatchedAadFailsClosedWithoutCallingNetwork(): void
    {
        $decryptCount = 0;
        $secretBox = $this->createSecretBox($decryptCount);
        $recordedCalls = [];
        $httpClient = $this->createHttpClient(new Response(200, '{}'), $recordedCalls);

        // Encrypt under provider-a, then attempt to use the ciphertext under provider-b (AAD mismatch).
        $encryptedForA = $secretBox->encrypt(str_repeat('c', 24), AiProviderSettings::keyAad('provider-a'));
        $mismatchedSettings = new AiProviderSettings(
            enabled: true,
            providerId: 'provider-b',
            baseUrl: 'https://api.ai.example/v1',
            defaultModel: 'gpt-test',
            encryptedApiKey: $encryptedForA,
        );

        $provider = new OpenAiCompatibleProvider($mismatchedSettings, $secretBox, $httpClient);

        try {
            $provider->complete(new AiCompletionRequest([new AiMessage(AiMessage::ROLE_USER, 'Hello')]));
            self::fail('Mismatched SecretBox AAD must fail closed.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_CREDENTIAL_ERROR, $e->reasonCode);
        }

        self::assertSame([], $recordedCalls);
    }

    public function testTransportSsrfRejectionHttpErrorAndMalformedResponseFailClosedWithoutKeyLeak(): void
    {
        $decryptCount = 0;
        $secretBox = $this->createSecretBox($decryptCount);
        $plainKey = 'placeholder-' . str_repeat('d', 20);
        $settings = AiProviderSettings::createWithApiKey(
            secretBox: $secretBox,
            providerId: 'openai-main',
            baseUrl: 'https://api.ai.example/v1',
            defaultModel: 'gpt-test',
            plainApiKey: $plainKey,
            enabled: true,
        );

        $request = new AiCompletionRequest([new AiMessage(AiMessage::ROLE_USER, 'Hi')]);

        // 1. SSRF / transport exception from OutboundHttpClient fails closed without leaking key.
        $ssrfClient = $this->createThrowingHttpClient(
            'Blocked private IP 169.254.169.254 for key ' . $plainKey,
        );
        $ssrfProvider = new OpenAiCompatibleProvider($settings, $secretBox, $ssrfClient);

        try {
            $ssrfProvider->complete($request);
            self::fail('SSRF/transport failure must throw AiProviderException.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_TRANSPORT_ERROR, $e->reasonCode);
            self::assertStringNotContainsString($plainKey, $e->getMessage());
        }

        // 2. Upstream HTTP 500 fails closed without leaking key.
        $calls = [];
        $errorClient = $this->createHttpClient(new Response(500, 'upstream error'), $calls);
        $errorProvider = new OpenAiCompatibleProvider($settings, $secretBox, $errorClient);

        try {
            $errorProvider->complete($request);
            self::fail('HTTP 500 must throw AiProviderException.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_PROVIDER_HTTP_ERROR, $e->reasonCode);
            self::assertStringNotContainsString($plainKey, $e->getMessage());
        }

        // 3. Malformed JSON response fails closed.
        $badClient = $this->createHttpClient(new Response(200, '{"choices":[]}'), $calls);
        $badProvider = new OpenAiCompatibleProvider($settings, $secretBox, $badClient);

        try {
            $badProvider->complete($request);
            self::fail('Malformed AI response must throw AiProviderException.');
        } catch (AiProviderException $e) {
            self::assertSame(AiProviderException::REASON_INVALID_RESPONSE, $e->reasonCode);
        }
    }

    public function testSettingsRejectInsecureNonHttpsBaseUrlAndIncompleteEnabledConfig(): void
    {
        $invalidUrls = [
            'http://api.ai.example/v1',
            'https://user:pass@api.ai.example/v1',
            'https://api.ai.example/v1?foo=bar',
            'https://api.ai.example/v1#frag',
            'ftp://api.ai.example/v1',
        ];

        foreach ($invalidUrls as $url) {
            try {
                new AiProviderSettings(enabled: false, providerId: 'test', baseUrl: $url);
                self::fail("URL '{$url}' must be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        new AiProviderSettings(
            enabled: true,
            providerId: 'openai-main',
            baseUrl: 'https://api.ai.example/v1',
            defaultModel: 'gpt-test',
            encryptedApiKey: '',
        );
    }

    private function createSecretBox(int &$decryptCount): SecretBox
    {
        return new class ($decryptCount) implements SecretBox {
            public function __construct(private int &$decryptCount)
            {
            }

            public function encrypt(string $plaintext, string $associatedData): string
            {
                $mac = hash_hmac('sha256', $associatedData . '|' . $plaintext, 'test-box-key');

                return 'v1:' . base64_encode($associatedData . "\0" . $plaintext) . ':' . $mac;
            }

            public function decrypt(string $envelope, string $associatedData): string
            {
                $this->decryptCount++;
                $parts = explode(':', $envelope, 3);
                if (count($parts) !== 3 || $parts[0] !== 'v1') {
                    throw new RuntimeException('Invalid envelope.');
                }

                $raw = base64_decode($parts[1], true);
                if (!is_string($raw) || !str_contains($raw, "\0")) {
                    throw new RuntimeException('Corrupted payload.');
                }

                [$aad, $plaintext] = explode("\0", $raw, 2);
                $expectedMac = hash_hmac('sha256', $associatedData . '|' . $plaintext, 'test-box-key');

                if ($aad !== $associatedData || !hash_equals($expectedMac, $parts[2])) {
                    throw new RuntimeException('AAD or MAC mismatch.');
                }

                return $plaintext;
            }

            public function needsReencrypt(string $envelope): bool
            {
                return false;
            }
        };
    }

    /**
     * @param list<array{method: string, url: string, headers: array<string, string>, body: string, timeoutSec: int, maxBodyBytes: int}> $recordedCalls
     */
    private function createHttpClient(Response $response, array &$recordedCalls): OutboundHttpClient
    {
        return new class ($response, $recordedCalls) implements OutboundHttpClient {
            /**
             * @param list<array{method: string, url: string, headers: array<string, string>, body: string, timeoutSec: int, maxBodyBytes: int}> $recordedCalls
             */
            public function __construct(
                private readonly Response $response,
                private array &$recordedCalls,
            ) {
            }

            public function send(
                string $method,
                string $url,
                array $headers = [],
                string $body = '',
                int $timeoutSec = 10,
                int $maxBodyBytes = 1048576,
            ): Response {
                $this->recordedCalls[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body' => $body,
                    'timeoutSec' => $timeoutSec,
                    'maxBodyBytes' => $maxBodyBytes,
                ];

                return $this->response;
            }
        };
    }

    private function createThrowingHttpClient(string $message): OutboundHttpClient
    {
        return new class ($message) implements OutboundHttpClient {
            public function __construct(private readonly string $message)
            {
            }

            public function send(
                string $method,
                string $url,
                array $headers = [],
                string $body = '',
                int $timeoutSec = 10,
                int $maxBodyBytes = 1048576,
            ): Response {
                throw new RuntimeException($this->message);
            }
        };
    }
}
