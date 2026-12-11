<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Cache;

/**
 * Builds page-cache keys.
 *
 * A page key must distinguish everything that changes the bytes: the locale, the representation
 * (HTML, Markdown, llms.txt), the theme, and the path with its query. The **format version** is
 * part of the key so that changing the stored envelope — adding a field, changing how headers are
 * filtered — retires every old entry at once instead of requiring a manual flush.
 *
 * Path and query are hashed rather than embedded: they can contain characters the key rules reject
 * and can be long, and a hash keeps the key inside the 200-character limit without truncation.
 */
final class PageCacheKey
{
    /**
     * Bump when the stored page envelope or its header filtering changes.
     */
    public const FORMAT_VERSION = 'v1';

    /**
     * @param array<string, string> $query
     */
    public static function build(
        string $path,
        array $query = [],
        string $locale = 'en',
        string $representation = 'html',
        string $theme = 'default',
        string $formatVersion = self::FORMAT_VERSION,
    ): string {
        ksort($query);

        $material = $path;

        foreach ($query as $name => $value) {
            $material .= "\0" . $name . '=' . $value;
        }

        return CacheKey::build('page', [
            'locale' => $locale,
            'theme' => $theme,
            // Only public renderings are ever stored, so visibility is a constant dimension: it
            // documents the promise in the key itself.
            'visibility' => 'public',
            'representation' => $representation,
            'format' => $formatVersion,
            'path' => substr(hash('sha256', $material), 0, 32),
        ]);
    }
}
