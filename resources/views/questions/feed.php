<?php

declare(strict_types=1);

/**
 * Server-rendered question feed with keyset pagination and zero JS required (UI-002).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $heading
 * @var string $emptyMessage
 * @var string $paginationLabel
 * @var string $nextPageLabel
 * @var string $endOfListLabel
 * @var list<array{projection: \QuestionAnswer\Contracts\Content\ReadProjection, url: string, excerpt: string, answerCount: int, score: int}> $items
 * @var string|null $nextPageUrl
 */
?>
<section aria-labelledby="qa-feed-heading">
<h1 id="qa-feed-heading"><?= $e->html($heading) ?></h1>
<?php if ($items === []) : ?>
<p class="qa-empty-state" role="status"><?= $e->html($emptyMessage) ?></p>
<?php else : ?>
<ol class="qa-feed-list">
<?php foreach ($items as $item) : ?>
<li class="qa-feed-item">
<article class="qa-card" lang="<?= $e->attr($item['projection']->document->locale) ?>">
<h2 class="qa-card-title" dir="auto"><a href="<?= $e->url($item['url']) ?>"><?= $e->html($item['projection']->document->title) ?></a></h2>
<p class="qa-card-excerpt" dir="auto"><?= $e->html($item['excerpt']) ?></p>
<p class="qa-card-meta">
<span><?= $e->html($item['projection']->document->authorName) ?></span>
<span><?= $e->html((string) $item['answerCount']) ?> answers</span>
<span><?= $e->html((string) $item['score']) ?> votes</span>
<time datetime="<?= $e->attr($item['projection']->document->updatedAt) ?>"><?= $e->html($item['projection']->document->updatedAt) ?></time>
</p>
</article>
</li>
<?php endforeach; ?>
</ol>
<nav class="qa-pagination" aria-label="<?= $e->attr($paginationLabel) ?>">
<?php if ($nextPageUrl !== null) : ?>
<a class="qa-pagination-link" rel="next" href="<?= $e->url($nextPageUrl) ?>"><?= $e->html($nextPageLabel) ?></a>
<?php else : ?>
<p class="qa-end-of-list" role="status"><?= $e->html($endOfListLabel) ?></p>
<?php endif; ?>
</nav>
<?php endif; ?>
</section>
