<?php

declare(strict_types=1);

namespace QuestionAnswer\Modules\Seo;

use InvalidArgumentException;
use QuestionAnswer\Contracts\Seo\StructuredData;

/**
 * Builds schema.org JSON-LD graphs for public Q&A resources (SEO-003, ADR 0002 D6).
 *
 * Returns a JSON-serializable array and never serializes it itself: the framework's
 * `Escaper::jsonLd()` owns the `<script type="application/ld+json">` encoding boundary.
 * Non-public resources (draft, private, moderated, deleted) and unknown locales are
 * refused fail-closed with `InvalidArgumentException` (SEC-D-04).
 */
final class StructuredDataGraphBuilder implements StructuredData
{
    private const SCHEMA_CONTEXT = 'https://schema.org';

    /**
     * Lowercased locale => canonical configured locale tag.
     *
     * @var array<string, string>
     */
    private readonly array $availableLocales;

    /**
     * @var callable(string, string): ?StructuredQuestion
     */
    private $questionLoader;

    /**
     * @param list<string>                                  $availableLocales Installed and enabled locales.
     * @param callable(string, string): ?StructuredQuestion $questionLoader   Loads a question by ($resourceId, $locale).
     *
     * @throws InvalidArgumentException When $availableLocales is empty.
     */
    public function __construct(
        array $availableLocales,
        callable $questionLoader,
    ) {
        if ($availableLocales === []) {
            throw new InvalidArgumentException('At least one locale must be available.');
        }

        $map = [];

        foreach ($availableLocales as $tag) {
            $trimmed = trim($tag);

            if ($trimmed !== '') {
                $map[strtolower($trimmed)] = $trimmed;
            }
        }

        if ($map === []) {
            throw new InvalidArgumentException('At least one valid locale must be available.');
        }

        $this->availableLocales = $map;
        $this->questionLoader = $questionLoader;
    }

    public function graph(string $resourceType, string $resourceId, string $locale): array
    {
        $canonicalLocale = $this->validateLocale($locale);

        if ($resourceType !== self::TYPE_QUESTION) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported or unavailable structured data resource type "%s".',
                $resourceType
            ));
        }

        $question = ($this->questionLoader)($resourceId, $canonicalLocale);

        if ($question === null || !$question->visibility->isPublic()) {
            throw new InvalidArgumentException(sprintf(
                'Question "%s" is not publicly visible in locale "%s".',
                $resourceId,
                $canonicalLocale
            ));
        }

        return $this->buildQuestionGraph($question, $canonicalLocale);
    }

    /**
     * Build a `BreadcrumbList` node matching visible page breadcrumbs.
     *
     * @param list<BreadcrumbItem> $breadcrumbs
     *
     * @return array<string, mixed>
     */
    public function breadcrumbList(string $canonicalUrl, array $breadcrumbs): array
    {
        $items = [];
        $position = 1;

        foreach ($breadcrumbs as $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $position,
                'name' => self::plainText($crumb->name),
                'item' => $crumb->url,
            ];
            $position++;
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $canonicalUrl . '#breadcrumb',
            'itemListElement' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildQuestionGraph(StructuredQuestion $question, string $locale): array
    {
        $canonicalUrl = $question->canonicalUrl;
        $acceptedAnswer = null;
        $suggestedAnswers = [];
        $publicAnswerCount = 0;

        foreach ($question->answers as $answer) {
            if (!$answer->visibility->isPublic()) {
                continue;
            }

            $publicAnswerCount++;
            $node = $this->buildAnswerNode($canonicalUrl, $answer);

            if ($answer->accepted && $acceptedAnswer === null) {
                $acceptedAnswer = $node;
            } else {
                $suggestedAnswers[] = $node;
            }
        }

        $questionNode = [
            '@type' => 'Question',
            '@id' => $canonicalUrl . '#question',
            'name' => self::plainText($question->title),
            'text' => self::plainText($question->bodyText),
            'url' => $canonicalUrl,
            'inLanguage' => $locale,
            'dateCreated' => $question->createdAt,
            'upvoteCount' => $question->upvoteCount,
            'answerCount' => $publicAnswerCount,
            'author' => $this->buildPersonNode($question->authorName, $question->authorUrl),
        ];

        if ($question->updatedAt !== null && $question->updatedAt !== '') {
            $questionNode['dateModified'] = $question->updatedAt;
        }

        if ($acceptedAnswer !== null) {
            $questionNode['acceptedAnswer'] = $acceptedAnswer;
        }

        if ($suggestedAnswers !== []) {
            $questionNode['suggestedAnswer'] = $suggestedAnswers;
        }

        $questionComments = $this->buildCommentNodes($canonicalUrl, $question->comments);

        if ($questionComments !== []) {
            $questionNode['comment'] = $questionComments;
        }

        $qaPageNode = [
            '@type' => 'QAPage',
            '@id' => $canonicalUrl . '#qapage',
            'url' => $canonicalUrl,
            'inLanguage' => $locale,
            'mainEntity' => $questionNode,
        ];

        if ($question->siteUrl !== null && $question->siteUrl !== '') {
            $qaPageNode['isPartOf'] = [
                '@id' => rtrim($question->siteUrl, '/') . '#website',
            ];
        }

        $graph = [$qaPageNode];

        if ($question->breadcrumbs !== []) {
            $graph[] = $this->breadcrumbList($canonicalUrl, $question->breadcrumbs);
        }

        return [
            '@context' => self::SCHEMA_CONTEXT,
            '@graph' => $graph,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAnswerNode(string $canonicalUrl, StructuredAnswer $answer): array
    {
        $anchor = $canonicalUrl . '#answer-' . rawurlencode($answer->id);

        $node = [
            '@type' => 'Answer',
            '@id' => $anchor,
            'url' => $anchor,
            'text' => self::plainText($answer->text),
            'dateCreated' => $answer->createdAt,
            'upvoteCount' => $answer->upvoteCount,
            'author' => $this->buildPersonNode($answer->authorName, $answer->authorUrl),
        ];

        if ($answer->updatedAt !== null && $answer->updatedAt !== '') {
            $node['dateModified'] = $answer->updatedAt;
        }

        $comments = $this->buildCommentNodes($canonicalUrl, $answer->comments);

        if ($comments !== []) {
            $node['comment'] = $comments;
        }

        return $node;
    }

    /**
     * @param list<StructuredComment> $comments
     *
     * @return list<array<string, mixed>>
     */
    private function buildCommentNodes(string $canonicalUrl, array $comments): array
    {
        $nodes = [];

        foreach ($comments as $comment) {
            if (!$comment->visibility->isPublic()) {
                continue;
            }

            $nodes[] = [
                '@type' => 'Comment',
                '@id' => $canonicalUrl . '#comment-' . rawurlencode($comment->id),
                'text' => self::plainText($comment->text),
                'dateCreated' => $comment->createdAt,
                'author' => $this->buildPersonNode($comment->authorName, $comment->authorUrl),
            ];
        }

        return $nodes;
    }

    /**
     * @return array<string, string>
     */
    private function buildPersonNode(string $name, ?string $url): array
    {
        $person = [
            '@type' => 'Person',
            'name' => self::plainText($name),
        ];

        if ($url !== null && $url !== '') {
            $person['url'] = $url;
        }

        return $person;
    }

    private function validateLocale(string $locale): string
    {
        $key = strtolower(trim($locale));

        if (!isset($this->availableLocales[$key])) {
            throw new InvalidArgumentException(sprintf('Locale "%s" is not served.', $locale));
        }

        return $this->availableLocales[$key];
    }

    /**
     * Normalize values to plain text without HTML tags or pre-escaped entities.
     */
    private static function plainText(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $stripped = strip_tags($decoded);
        $clean = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $stripped) ?? $stripped;

        return trim($clean);
    }
}
