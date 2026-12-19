<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Security\SecretBox;
use Throwable;

/**
 * OpenAI-compatible HTTP chat completions adapter (AI-001, SEC-D-05, SEC-E-03, SEC-E-05).
 *
 * - Off by default: refuses immediately without decrypting keys or calling the network
 *   when `AiProviderSettings::isConfigured()` is false.
 * - Decrypts the provider API key via `SecretBox` using `ai_provider:<providerId>` AAD
 *   and sends it only in the `Authorization` header (never in prompts or error messages).
 * - Routes every outbound call exclusively through `OutboundHttpClient` so SSRF, TLS,
 *   timeout, and response-size controls are always enforced.
 */
final class OpenAiCompatibleProvider implements AiProvider
{
    public function __construct(
        private readonly AiProviderSettings $settings,
        private readonly SecretBox $secretBox,
        private readonly OutboundHttpClient $httpClient,
    ) {
    }

    public function providerId(): string
    {
        return $this->settings->providerId !== '' ? $this->settings->providerId : 'openai-compatible';
    }

    public function isEnabled(): bool
    {
        return $this->settings->isConfigured();
    }

    public function complete(AiCompletionRequest $request): AiCompletionResponse
    {
        if (!$this->settings->isConfigured()) {
            throw AiProviderException::because(
                AiProviderException::REASON_AI_DISABLED,
                'AI provider is disabled or not fully configured.',
            );
        }

        try {
            $apiKey = $this->secretBox->decrypt(
                $this->settings->encryptedApiKey,
                AiProviderSettings::keyAad($this->settings->providerId),
            );
        } catch (Throwable) {
            throw AiProviderException::because(
                AiProviderException::REASON_CREDENTIAL_ERROR,
                'Unable to decrypt AI provider API key.',
            );
        }

        if (trim($apiKey) === '') {
            throw AiProviderException::because(
                AiProviderException::REASON_CREDENTIAL_ERROR,
                'Decrypted AI provider API key is empty.',
            );
        }

        $model = $request->model ?? $this->settings->defaultModel;
        $timeout = $request->timeoutSec !== null
            ? min($request->timeoutSec, $this->settings->timeoutSec)
            : $this->settings->timeoutSec;

        $payload = json_encode(
            [
                'model' => $model,
                'messages' => array_map(
                    static fn (AiMessage $message): array => $message->toArray(),
                    $request->messages,
                ),
                'max_tokens' => $request->maxTokens,
                'temperature' => $request->temperature,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        $endpoint = $this->settings->baseUrl . '/chat/completions';

        try {
            $response = $this->httpClient->send(
                method: 'POST',
                url: $endpoint,
                headers: [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                body: $payload,
                timeoutSec: $timeout,
                maxBodyBytes: $this->settings->maxResponseBytes,
            );
        } catch (Throwable) {
            throw AiProviderException::because(
                AiProviderException::REASON_TRANSPORT_ERROR,
                'Outbound AI provider request failed or was blocked by SSRF/transport policy.',
            );
        }

        if ($response->status < 200 || $response->status >= 300) {
            throw AiProviderException::because(
                AiProviderException::REASON_PROVIDER_HTTP_ERROR,
                sprintf('AI provider returned HTTP status %d.', $response->status),
            );
        }

        return $this->parseResponse($response->body, $model);
    }

    private function parseResponse(string $rawBody, string $requestedModel): AiCompletionResponse
    {
        $decoded = json_decode($rawBody, true);

        if (!is_array($decoded)) {
            throw AiProviderException::because(
                AiProviderException::REASON_INVALID_RESPONSE,
                'AI provider response is not valid JSON.',
            );
        }

        $choices = $decoded['choices'] ?? null;

        if (!is_array($choices) || !isset($choices[0]) || !is_array($choices[0])) {
            throw AiProviderException::because(
                AiProviderException::REASON_INVALID_RESPONSE,
                'AI provider response is missing choices[0].',
            );
        }

        $firstChoice = $choices[0];
        $message = $firstChoice['message'] ?? null;

        if (!is_array($message) || !is_string($message['content'] ?? null)) {
            throw AiProviderException::because(
                AiProviderException::REASON_INVALID_RESPONSE,
                'AI provider response is missing choices[0].message.content.',
            );
        }

        $usageRaw = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];
        $promptTokens = is_int($usageRaw['prompt_tokens'] ?? null) && $usageRaw['prompt_tokens'] >= 0
            ? $usageRaw['prompt_tokens']
            : 0;
        $completionTokens = is_int($usageRaw['completion_tokens'] ?? null) && $usageRaw['completion_tokens'] >= 0
            ? $usageRaw['completion_tokens']
            : 0;
        $totalTokens = is_int($usageRaw['total_tokens'] ?? null) && $usageRaw['total_tokens'] >= 0
            ? $usageRaw['total_tokens']
            : $promptTokens + $completionTokens;

        $responseModel = is_string($decoded['model'] ?? null) && trim($decoded['model']) !== ''
            ? trim($decoded['model'])
            : $requestedModel;

        $finishReason = is_string($firstChoice['finish_reason'] ?? null)
            ? $firstChoice['finish_reason']
            : null;

        return new AiCompletionResponse(
            content: $message['content'],
            providerId: $this->providerId(),
            model: $responseModel,
            usage: new AiUsage($promptTokens, $completionTokens, $totalTokens),
            finishReason: $finishReason,
        );
    }
}
