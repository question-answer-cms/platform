<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Content\Visibility;

/**
 * Builds Open Graph, article timestamp, locale alternate, and Twitter/X card meta tags (SEO-004, ADR 0002 D7).
 *
 * Refuses non-public resources fail-closed (SEC-D-04).
 */
final class OpenGraphBuilder
{
    private const MAX_ALT_LENGTH = 120;

    public function __construct(
        private readonly SocialCardGenerator $cards,
        private readonly string $siteName,
        private readonly ?string $twitterSite = null,
    ) {
    }

    /**
     * Build Open Graph + article + Twitter metadata for a public question page.
     *
     * @param list<string> $publishedLocales All published locales for this question.
     * @param list<string> $tags             Topic/tag labels.
     *
     * @throws InvalidArgumentException When the question is not publicly visible.
     */
    public function forQuestion(
        string $questionId,
        string $revision,
        string $title,
        string $description,
        string $canonicalUrl,
        string $locale,
        array $publishedLocales,
        string $publishedTime,
        string $modifiedTime,
        Visibility $visibility,
        ?string $authorName = null,
        ?string $section = null,
        array $tags = [],
    ): OpenGraphMetadata {
        if (!$visibility->isPublic()) {
            throw new InvalidArgumentException('Open Graph metadata cannot be generated for non-public questions.');
        }

        $cleanTitle = MarkdownDocumentRenderer::sanitizeInline($title);
        $cleanDescription = MarkdownDocumentRenderer::sanitizeInline($description);
        $cleanAlt = $this->truncateAlt($cleanTitle);
        $imageUrl = $this->cards->cardUrlForRevision($questionId, $revision);
        $usingDefault = !$this->cards->isGenerationAvailable();

        $meta = [
            new MetaTag('property', 'og:title', $cleanTitle),
            new MetaTag('property', 'og:type', 'article'),
            new MetaTag('property', 'og:url', $canonicalUrl),
            new MetaTag('property', 'og:image', $imageUrl),
            new MetaTag('property', 'og:image:width', (string) SocialCardGenerator::WIDTH),
            new MetaTag('property', 'og:image:height', (string) SocialCardGenerator::HEIGHT),
            new MetaTag('property', 'og:image:alt', $cleanAlt),
            new MetaTag('property', 'og:image:type', 'image/png'),
            new MetaTag('property', 'og:description', $cleanDescription),
            new MetaTag('property', 'og:site_name', MarkdownDocumentRenderer::sanitizeInline($this->siteName)),
            new MetaTag('property', 'og:locale', self::ogLocale($locale)),
        ];

        $activeOgLocale = self::ogLocale($locale);
        $seenAlternates = [$activeOgLocale => true];

        foreach ($publishedLocales as $altLocale) {
            $ogAlt = self::ogLocale($altLocale);

            if ($ogAlt !== '' && !isset($seenAlternates[$ogAlt])) {
                $seenAlternates[$ogAlt] = true;
                $meta[] = new MetaTag('property', 'og:locale:alternate', $ogAlt);
            }
        }

        $meta[] = new MetaTag('property', 'article:published_time', $publishedTime);
        $meta[] = new MetaTag('property', 'article:modified_time', $modifiedTime);

        if ($authorName !== null && trim($authorName) !== '') {
            $meta[] = new MetaTag('property', 'article:author', MarkdownDocumentRenderer::sanitizeInline($authorName));
        }

        if ($section !== null && trim($section) !== '') {
            $meta[] = new MetaTag('property', 'article:section', MarkdownDocumentRenderer::sanitizeInline($section));
        }

        foreach ($tags as $tagLabel) {
            $cleanTag = MarkdownDocumentRenderer::sanitizeInline($tagLabel);

            if ($cleanTag !== '') {
                $meta[] = new MetaTag('property', 'article:tag', $cleanTag);
            }
        }

        $meta[] = new MetaTag('name', 'twitter:card', 'summary_large_image');
        $meta[] = new MetaTag('name', 'twitter:title', $cleanTitle);
        $meta[] = new MetaTag('name', 'twitter:description', $cleanDescription);
        $meta[] = new MetaTag('name', 'twitter:image', $imageUrl);
        $meta[] = new MetaTag('name', 'twitter:image:alt', $cleanAlt);

        if ($this->twitterSite !== null && trim($this->twitterSite) !== '') {
            $meta[] = new MetaTag('name', 'twitter:site', MarkdownDocumentRenderer::sanitizeInline($this->twitterSite));
        }

        return new OpenGraphMetadata(
            tags: $meta,
            imageUrl: $imageUrl,
            usingDefaultCard: $usingDefault,
        );
    }

    private static function ogLocale(string $bcp47): string
    {
        return str_replace('-', '_', trim($bcp47));
    }

    private function truncateAlt(string $title): string
    {
        if (strlen($title) <= self::MAX_ALT_LENGTH) {
            return $title;
        }

        return rtrim(substr($title, 0, self::MAX_ALT_LENGTH - 3)) . '...';
    }
}
