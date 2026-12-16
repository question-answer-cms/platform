<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

/**
 * Canonical tag naming convention for SEO/agent artifacts registered in the
 * invalidation bus (PERF-005, ADR 0003 D5).
 *
 * Pure value helper with zero dependencies on `app/Core/` to preserve the
 * four-layer architecture boundary.
 */
final class SeoArtifactTagMap
{
    /**
     * @return list<string>
     */
    public static function sitemapTags(string $resourceType, string $locale): array
    {
        return [
            sprintf('artifact:sitemap:%s:%s', strtolower(trim($resourceType)), strtolower(trim($locale))),
        ];
    }

    /**
     * @return list<string>
     */
    public static function feedTags(string $locale): array
    {
        return [
            sprintf('artifact:feed:%s', strtolower(trim($locale))),
        ];
    }

    /**
     * @return list<string>
     */
    public static function llmsTxtTags(): array
    {
        return ['artifact:llms'];
    }

    /**
     * @return list<string>
     */
    public static function markdownTags(string $resourceType, string $resourceId, string $locale): array
    {
        return [
            sprintf(
                'artifact:markdown:%s:%s:%s',
                strtolower(trim($resourceType)),
                trim($resourceId),
                strtolower(trim($locale))
            ),
        ];
    }

    /**
     * @return list<string>
     */
    public static function socialCardTags(string $resourceType, string $resourceId): array
    {
        return [
            sprintf('artifact:social_card:%s:%s', strtolower(trim($resourceType)), trim($resourceId)),
        ];
    }
}
