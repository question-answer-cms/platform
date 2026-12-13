<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Content;

/**
 * The surfaces one projection is rendered for.
 *
 * They share a projection precisely so they cannot disagree: a JSON-LD payload that says one thing
 * while the HTML says another is an SEO defect and, for a Q&A site, a correctness defect.
 */
enum Representation: string
{
    case Html = 'html';
    case Markdown = 'markdown';
    case JsonLd = 'json-ld';
    case Feed = 'feed';
    case Sitemap = 'sitemap';
}
