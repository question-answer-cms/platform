<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use QuestionAnswer\Contracts\Http\OutboundHttpClient;
use QuestionAnswer\Contracts\Security\SecretBox;

/**
 * Optional AI gateway entry point (AI-001).
 *
 * When no provider is configured or AI is disabled (the default), resolves to
 * `NullAiProvider` so no AI code path runs and zero outbound HTTP requests are made.
 */
final class AiGateway
{
    private readonly AiProvider $provider;

    public function __construct(
        private readonly AiProviderSettings $settings,
        ?AiProvider $provider = null,
    ) {
        $this->provider = ($this->settings->isConfigured() && $provider !== null)
            ? $provider
            : new NullAiProvider();
    }

    /**
     * Build an `AiGateway` from settings using `OpenAiCompatibleProvider` only when enabled.
     */
    public static function fromSettings(
        AiProviderSettings $settings,
        SecretBox $secretBox,
        OutboundHttpClient $httpClient,
    ): self {
        if (!$settings->isConfigured()) {
            return new self($settings, new NullAiProvider());
        }

        return new self(
            $settings,
            new OpenAiCompatibleProvider($settings, $secretBox, $httpClient),
        );
    }

    public function isEnabled(): bool
    {
        return $this->settings->isConfigured() && $this->provider->isEnabled();
    }

    public function providerId(): string
    {
        return $this->provider->providerId();
    }

    public function settings(): AiProviderSettings
    {
        return $this->settings;
    }

    /**
     * Execute a completion request only when an AI provider is explicitly configured and enabled.
     *
     * @throws AiProviderException
     */
    public function complete(AiCompletionRequest $request): AiCompletionResponse
    {
        if (!$this->isEnabled()) {
            throw AiProviderException::because(
                AiProviderException::REASON_AI_DISABLED,
                'AI gateway is disabled; no provider is configured.',
            );
        }

        return $this->provider->complete($request);
    }
}
