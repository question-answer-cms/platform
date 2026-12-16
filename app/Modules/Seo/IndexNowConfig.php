<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;

/**
 * Validated configuration for IndexNow publication notifications (SEO-008, ADR 0002 D10).
 */
final readonly class IndexNowConfig
{
    public const DEFAULT_ENDPOINT = 'https://api.indexnow.org/indexnow';

    public const MAX_URLS_PER_BATCH = 10000;

    private const KEY_PATTERN = '/^[a-zA-Z0-9-]{8,128}$/';

    public string $siteBaseUrl;

    public string $host;

    public string $endpointUrl;

    /**
     * @throws InvalidArgumentException When base URL, key, endpoint, or batch cap is invalid.
     */
    public function __construct(
        string $siteBaseUrl,
        public string $key,
        string $endpointUrl = self::DEFAULT_ENDPOINT,
        public bool $enabled = true,
        public int $maxUrlsPerBatch = self::MAX_URLS_PER_BATCH,
        public int $timeoutSec = 10,
    ) {
        $normalizedBase = rtrim(trim($siteBaseUrl), '/');

        if (
            $normalizedBase === ''
            || preg_match('/[\x00-\x1f\x7f\s]/', $normalizedBase) === 1
            || preg_match('#^https?://#i', $normalizedBase) !== 1
        ) {
            throw new InvalidArgumentException(sprintf('Invalid IndexNow siteBaseUrl "%s".', $siteBaseUrl));
        }

        $host = parse_url($normalizedBase, PHP_URL_HOST);

        if (!is_string($host) || $host === '') {
            throw new InvalidArgumentException(sprintf('Unable to extract host from "%s".', $siteBaseUrl));
        }

        if (preg_match(self::KEY_PATTERN, $this->key) !== 1) {
            throw new InvalidArgumentException('IndexNow key must be 8 to 128 ASCII letters, digits, or hyphens.');
        }

        $normalizedEndpoint = trim($endpointUrl);

        if (
            $normalizedEndpoint === ''
            || preg_match('/[\x00-\x1f\x7f\s]/', $normalizedEndpoint) === 1
            || preg_match('#^https://#i', $normalizedEndpoint) !== 1
        ) {
            throw new InvalidArgumentException('IndexNow endpoint must be a valid https:// URL.');
        }

        if ($this->maxUrlsPerBatch < 1 || $this->maxUrlsPerBatch > self::MAX_URLS_PER_BATCH) {
            throw new InvalidArgumentException('IndexNow maxUrlsPerBatch must be between 1 and 10000.');
        }

        if ($this->timeoutSec < 1 || $this->timeoutSec > 30) {
            throw new InvalidArgumentException('IndexNow timeoutSec must be between 1 and 30.');
        }

        $this->siteBaseUrl = $normalizedBase;
        $this->host = strtolower($host);
        $this->endpointUrl = $normalizedEndpoint;
    }

    public function keyFilePath(): string
    {
        return '/' . $this->key . '.txt';
    }

    public function keyLocationUrl(): string
    {
        return $this->siteBaseUrl . $this->keyFilePath();
    }
}
