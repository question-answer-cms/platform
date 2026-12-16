<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Http\Response;
use RuntimeException;

/**
 * Generates and revision-caches 1200x630 PNG social cards for public questions (SEO-004, ADR 0002 D7).
 *
 * Security & hosting guarantees:
 * - Renders only title, site mark, and topic — zero avatars, zero remote images, zero personal data.
 * - Strict identifier validation (`[a-zA-Z0-9_-]{1,64}`) prevents path traversal (SEC-C-07).
 * - Output is bounded to 1200x630 and strictly under 8 MB.
 * - Cached on disk by `(questionId, revision)` and served with `Cache-Control: public, max-age=31536000, immutable`.
 * - When GD is unavailable or generation is disabled, falls back cleanly to the default card
 *   without failing publishing or rendering.
 */
final class SocialCardGenerator
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    public const MAX_BYTES = 8388608;

    private const SEGMENT_PATTERN = '/^[a-zA-Z0-9_-]{1,64}$/';

    private readonly string $baseUrl;

    private readonly string $cacheDir;

    private readonly string $defaultCardPath;

    private readonly string $defaultCardUrl;

    private readonly bool $gdAvailable;

    /**
     * @var (callable(string, string, ?string): string)|null
     */
    private $customRenderer;

    /**
     * @param (callable(string, string, ?string): string)|null $customRenderer Optional PNG byte renderer for deterministic testing.
     *
     * @throws InvalidArgumentException When $baseUrl or $defaultCardPublicPath is invalid.
     */
    public function __construct(
        string $baseUrl,
        string $cacheDir,
        string $defaultCardFilePath,
        string $defaultCardPublicPath = '/assets/og-default.png',
        private readonly bool $enabled = true,
        ?bool $gdAvailable = null,
        ?callable $customRenderer = null,
    ) {
        $normalizedBase = rtrim(trim($baseUrl), '/');

        if (
            $normalizedBase === ''
            || preg_match('/[\x00-\x1f\x7f\s]/', $normalizedBase) === 1
            || preg_match('#^https?://#i', $normalizedBase) !== 1
        ) {
            throw new InvalidArgumentException(sprintf('Base URL must be a valid http(s) origin, got "%s".', $baseUrl));
        }

        if ($defaultCardPublicPath === '' || $defaultCardPublicPath[0] !== '/') {
            throw new InvalidArgumentException('Default card public path must be root-relative.');
        }

        $this->baseUrl = $normalizedBase;
        $this->cacheDir = rtrim($cacheDir, '/' . chr(92));
        $this->defaultCardPath = $defaultCardFilePath;
        $this->defaultCardUrl = $this->baseUrl . $defaultCardPublicPath;
        $this->gdAvailable = $gdAvailable ?? (
            $customRenderer !== null
            || (
                extension_loaded('gd')
                && function_exists('imagecreatetruecolor')
                && function_exists('imagepng')
            )
        );
        $this->customRenderer = $customRenderer;
    }

    public function isGenerationAvailable(): bool
    {
        return $this->enabled && $this->gdAvailable;
    }

    public function defaultCardUrl(): string
    {
        return $this->defaultCardUrl;
    }

    /**
     * Resolve the public card URL for a question revision (or default card when unavailable).
     */
    public function cardUrlForRevision(string $questionId, string $revision): string
    {
        $safeId = $this->validateSegment($questionId, 'Question ID');
        $safeRevision = $this->validateSegment($revision, 'Revision');

        if (!$this->isGenerationAvailable()) {
            return $this->defaultCardUrl;
        }

        return sprintf('%s/og/questions/%s/%s.png', $this->baseUrl, $safeId, $safeRevision);
    }

    /**
     * Generate (or return cached) 1200x630 PNG card for a question revision.
     *
     * Returns the absolute file path to the PNG (falling back to the default card when
     * image generation is unavailable or disabled).
     */
    public function ensureCard(
        string $questionId,
        string $revision,
        string $title,
        string $siteName,
        ?string $topic = null,
    ): string {
        $safeId = $this->validateSegment($questionId, 'Question ID');
        $safeRevision = $this->validateSegment($revision, 'Revision');

        if (!$this->isGenerationAvailable()) {
            return $this->defaultCardPath;
        }

        $targetDir = $this->cacheDir . DIRECTORY_SEPARATOR . $safeId;
        $targetFile = $targetDir . DIRECTORY_SEPARATOR . $safeRevision . '.png';

        if (is_file($targetFile)) {
            return $targetFile;
        }

        if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            throw new RuntimeException(sprintf('Unable to create social card cache directory "%s".', $targetDir));
        }

        $pngBytes = $this->customRenderer !== null
            ? ($this->customRenderer)($title, $siteName, $topic)
            : $this->renderPngBytes($title, $siteName, $topic);

        if (strlen($pngBytes) > self::MAX_BYTES) {
            throw new RuntimeException('Generated social card exceeds the 8 MB limit.');
        }

        $tmpFile = $targetFile . '.tmp.' . bin2hex(random_bytes(4));

        if (file_put_contents($tmpFile, $pngBytes) === false || !rename($tmpFile, $targetFile)) {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }

            throw new RuntimeException(sprintf('Unable to persist social card "%s".', $targetFile));
        }

        return $targetFile;
    }

    /**
     * Build an immutable HTTP 200 image/png response for a cached or default card.
     */
    public function toResponse(string $filePath, bool $immutable = true): Response
    {
        $bytes = file_get_contents($filePath);

        if ($bytes === false) {
            throw new RuntimeException(sprintf('Unable to read social card "%s".', $filePath));
        }

        $cacheControl = $immutable
            ? 'public, max-age=31536000, immutable'
            : 'public, max-age=86400';

        return new Response(
            status: 200,
            body: $bytes,
            headers: [
                'Content-Type' => 'image/png',
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
                'ETag' => sprintf('"og-%s"', hash('sha256', $bytes)),
            ],
        );
    }

    private function renderPngBytes(string $title, string $siteName, ?string $topic): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);

        $bg = imagecolorallocate($image, 15, 23, 42);
        $accent = imagecolorallocate($image, 56, 189, 248);
        $panel = imagecolorallocate($image, 30, 41, 59);
        $text = imagecolorallocate($image, 248, 250, 252);
        $muted = imagecolorallocate($image, 148, 163, 184);

        if ($bg === false || $accent === false || $panel === false || $text === false || $muted === false) {
            throw new RuntimeException('Failed to allocate colors for social card.');
        }

        imagefilledrectangle($image, 0, 0, self::WIDTH - 1, self::HEIGHT - 1, $bg);
        imagefilledrectangle($image, 0, 0, self::WIDTH - 1, 14, $accent);
        imagefilledrectangle($image, 60, 64, self::WIDTH - 61, self::HEIGHT - 65, $panel);

        $cleanSite = $this->asciiLabel($siteName, 48);
        imagestring($image, 5, 96, 100, $cleanSite, $accent);

        if ($topic !== null && trim($topic) !== '') {
            $cleanTopic = '#' . $this->asciiLabel($topic, 32);
            imagestring($image, 4, 96, 140, $cleanTopic, $muted);
        }

        $cleanTitle = $this->asciiLabel($title, 180);
        $wrapped = wordwrap($cleanTitle, 52, "\n", true);
        $lines = array_slice(explode("\n", $wrapped), 0, 5);
        $y = 220;

        foreach ($lines as $line) {
            imagestring($image, 5, 96, $y, $line, $text);
            $y += 38;
        }

        ob_start();
        $ok = imagepng($image, null, 6);
        $bytes = ob_get_clean();

        if (!$ok || !is_string($bytes) || $bytes === '') {
            throw new RuntimeException('Failed to encode PNG social card.');
        }

        return $bytes;
    }

    private function validateSegment(string $value, string $label): string
    {
        if (preg_match(self::SEGMENT_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must match [a-zA-Z0-9_-]{1,64}.', $label));
        }

        return $value;
    }

    private function asciiLabel(string $value, int $maxLength): string
    {
        $stripped = strip_tags($value);
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $stripped) ?? $stripped;
        $collapsed = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        if (strlen($collapsed) <= $maxLength) {
            return $collapsed;
        }

        return rtrim(substr($collapsed, 0, $maxLength - 3)) . '...';
    }
}
