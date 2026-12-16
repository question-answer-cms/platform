<?php

declare(strict_types=1);

/**
 * Server-rendered search page with zero-JS GET form, filter and locale preservation,
 * and screen-reader result-count announcements (UI-004).
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(), $e->attr(),
 * or $e->url(). Zero inline scripts or styles (SEC-C-03).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $heading
 * @var string $searchFormLabel
 * @var string $searchInputLabel
 * @var string $searchSubmitLabel
 * @var string $searchActionUrl
 * @var string $query
 * @var string $locale
 * @var bool $includeLocaleField
 * @var string $resultCountAnnouncement
 * @var string|null $fallbackDisclosure
 * @var string $emptyMessage
 * @var string $filtersLabel
 * @var list<array{label: string, href: string, active: bool}> $filterLinks
 * @var list<array{id: string, title: string, url: string, snippet: string, locale: string, answerCount: int, score: int, createdAt: string}> $results
 * @var string $paginationLabel
 * @var string $nextPageLabel
 * @var string $endOfListLabel
 * @var string|null $nextPageUrl
 */
?>
<section class="qa-search" aria-labelledby="qa-search-heading">
<h1 id="qa-search-heading"><?= $e->html($heading) ?></h1>
<form class="qa-search-form" role="search" aria-label="<?= $e->attr($searchFormLabel) ?>" method="get" action="<?= $e->url($searchActionUrl) ?>">
<label class="qa-search-label" for="qa-search-input"><?= $e->html($searchInputLabel) ?></label>
<input id="qa-search-input" class="qa-search-input" type="search" name="q" value="<?= $e->attr($query) ?>" maxlength="200">
<?php if ($includeLocaleField) : ?>
<input type="hidden" name="locale" value="<?= $e->attr($locale) ?>">
<?php endif; ?>
<button class="qa-button qa-button-primary" type="submit"><?= $e->html($searchSubmitLabel) ?></button>
</form>
<?php if ($filterLinks !== []) : ?>
<nav class="qa-search-filters" aria-label="<?= $e->attr($filtersLabel) ?>">
<ul class="qa-search-filter-list">
<?php foreach ($filterLinks as $filter) : ?>
<li><a class="qa-search-filter-link" href="<?= $e->url($filter['href']) ?>"<?php if ($filter['active']) : ?> aria-current="page"<?php endif; ?>><?= $e->html($filter['label']) ?></a></li>
<?php endforeach; ?>
</ul>
</nav>
<?php endif; ?>
<p class="qa-search-status" role="status" aria-live="polite" aria-atomic="true"><?= $e->html($resultCountAnnouncement) ?></p>
<?php if (isset($fallbackDisclosure) && $fallbackDisclosure !== '') : ?>
<p class="qa-search-disclosure" role="status" aria-live="polite"><?= $e->html($fallbackDisclosure) ?></p>
<?php endif; ?>
<?php if ($results === []) : ?>
<p class="qa-empty-state"><?= $e->html($emptyMessage) ?></p>
<?php else : ?>
<ol class="qa-search-results">
<?php foreach ($results as $item) : ?>
<li class="qa-search-result-item">
<article class="qa-card" lang="<?= $e->attr($item['locale']) ?>">
<h2 class="qa-card-title" dir="auto"><a href="<?= $e->url($item['url']) ?>"><?= $e->html($item['title']) ?></a></h2>
<p class="qa-card-excerpt" dir="auto"><?= $e->html($item['snippet']) ?></p>
<p class="qa-card-meta">
<span><?= $e->html((string) $item['answerCount']) ?> answers</span>
<span><?= $e->html((string) $item['score']) ?> votes</span>
<time datetime="<?= $e->attr($item['createdAt']) ?>"><?= $e->html($item['createdAt']) ?></time>
</p>
</article>
</li>
<?php endforeach; ?>
</ol>
<nav class="qa-pagination" aria-label="<?= $e->attr($paginationLabel) ?>">
<?php if ($nextPageUrl !== null) : ?>
<a class="qa-pagination-link" rel="next" href="<?= $e->url($nextPageUrl) ?>"><?= $e->html($nextPageLabel) ?></a>
<?php else : ?>
<p class="qa-end-of-list"><?= $e->html($endOfListLabel) ?></p>
<?php endif; ?>
</nav>
<?php endif; ?>
</section>
