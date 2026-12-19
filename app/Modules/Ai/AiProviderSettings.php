<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Ai;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Security\SecretBox;

/**
 * Immutable AI provider settings (AI-001, SEC-D-05, SEC-E-03, SEC-E-05).
 *
 * Off by default (`enabled = false`). Provider API keys are stored exclusively as
 * `SecretBox` AEAD ciphertext envelopes bound to immutable AAD (`ai_provider:<id>`).
 */
final readonly class AiProviderSettings
{
    public const DEFAULT_TIMEOUT_SEC = 15;
    public const MAX_TIMEOUT_SEC = 60;
    public const DEFAULT_MAX_RESPONSE_BYTES = 262144;
    public const MAX_RESPONSE_BYTES_CEILING = 2097152;

    private const PROVIDER_ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

    public string $providerId;

    public string $baseUrl;

    public string $defaultModel;

    public function __construct(
        public bool $enabled = false,
        string $providerId = '',
        string $baseUrl = '',
        string $defaultModel = '',
        public string $encryptedApiKey = '',
        public int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        public int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
    ) {
        if ($this->timeoutSec < 1 || $this->timeoutSec > self::MAX_TIMEOUT_SEC) {
            throw new InvalidArgumentException(sprintf(
                'AI provider timeoutSec must be between 1 and %d.',
                self::MAX_TIMEOUT_SEC,
            ));
        }

        if ($this->maxResponseBytes < 1024 || $this->maxResponseBytes > self::MAX_RESPONSE_BYTES_CEILING) {
            throw new InvalidArgumentException(sprintf(
                'AI provider maxResponseBytes must be between 1024 and %d.',
                self::MAX_RESPONSE_BYTES_CEILING,
            ));
        }

        $trimmedProviderId = trim($providerId);
        $trimmedBaseUrl = rtrim(trim($baseUrl), '/');
        $trimmedModel = trim($defaultModel);

        if ($trimmedProviderId !== '' && preg_match(self::PROVIDER_ID_PATTERN, $trimmedProviderId) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid AI provider ID "%s".', $providerId));
        }

        if ($trimmedBaseUrl !== '') {
            self::assertValidBaseUrl($trimmedBaseUrl);
        }

        if ($this->enabled) {
            if ($trimmedProviderId === '' || $trimmedBaseUrl === '' || $trimmedModel === '' || $this->encryptedApiKey === '') {
                throw new InvalidArgumentException(
                    'Enabled AI provider settings require providerId, https baseUrl, defaultModel, and SecretBox-encrypted API key.',
                );
            }
        }

        $this->providerId = $trimmedProviderId;
        $this->baseUrl = $trimmedBaseUrl;
        $this->defaultModel = $trimmedModel;
    }

    /**
     * Default off-by-default settings with no provider configured.
     */
    public static function disabled(): self
    {
        return new self(enabled: false);
    }

    /**
     * Encrypt a plaintext provider API key via `SecretBox` bound to `ai_provider:<id>`.
     *
     * Remains off by default (`enabled = false`) unless explicitly opted in.
     */
    public static function createWithApiKey(
        SecretBox $secretBox,
        string $providerId,
        string $baseUrl,
        string $defaultModel,
        string $plainApiKey,
        bool $enabled = false,
        int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
    ): self {
        $trimmedProviderId = trim($providerId);

        if ($trimmedProviderId === '' || preg_match(self::PROVIDER_ID_PATTERN, $trimmedProviderId) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid AI provider ID "%s".', $providerId));
        }

        if (trim($plainApiKey) === '') {
            throw new InvalidArgumentException('AI provider API key must not be empty.');
        }

        $encrypted = $secretBox->encrypt($plainApiKey, self::keyAad($trimmedProviderId));

        return new self(
            enabled: $enabled,
            providerId: $trimmedProviderId,
            baseUrl: $baseUrl,
            defaultModel: $defaultModel,
            encryptedApiKey: $encrypted,
            timeoutSec: $timeoutSec,
            maxResponseBytes: $maxResponseBytes,
        );
    }

    /**
     * Immutable associated data (AAD) binding an encrypted API key to its provider ID (SEC-D-05).
     */
    public static function keyAad(string $providerId): string
    {
        return 'ai_provider:' . trim($providerId);
    }

    public function isConfigured(): bool
    {
        return $this->enabled
            && $this->providerId !== ''
            && $this->baseUrl !== ''
            && $this->defaultModel !== ''
            && $this->encryptedApiKey !== '';
    }

    /**
     * Safe metadata projection for admin views or diagnostics; never exposes key material.
     *
     * @return array{enabled: bool, provider_id: string, base_url: string, default_model: string, has_api_key: bool, timeout_sec: int, max_response_bytes: int}
     */
    public function toSafeArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'provider_id' => $this->providerId,
            'base_url' => $this->baseUrl,
            'default_model' => $this->defaultModel,
            'has_api_key' => $this->encryptedApiKey !== '',
            'timeout_sec' => $this->timeoutSec,
            'max_response_bytes' => $this->maxResponseBytes,
        ];
    }

    /**
     * Prevent accidental leakage of encrypted or sensitive key data in debug dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'enabled' => $this->enabled,
            'providerId' => $this->providerId,
            'baseUrl' => $this->baseUrl,
            'defaultModel' => $this->defaultModel,
            'encryptedApiKey' => $this->encryptedApiKey === '' ? '' : '[REDACTED]',
            'timeoutSec' => $this->timeoutSec,
            'maxResponseBytes' => $this->maxResponseBytes,
        ];
    }

    private static function assertValidBaseUrl(string $url): void
    {
        if (
            str_contains($url, '\\')
            || str_contains($url, "\x7f")
            || preg_match('/[\x00-\x20]/', $url) === 1
        ) {
            throw new InvalidArgumentException('AI provider base URL contains disallowed characters.');
        }

        if (str_contains($url, '@') || str_contains($url, '?') || str_contains($url, '#')) {
            throw new InvalidArgumentException('AI provider base URL must not contain userinfo, query, or fragment.');
        }

        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException(sprintf('Invalid AI provider base URL "%s".', $url));
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new InvalidArgumentException('AI provider base URL must use https://.');
        }
    }
}
