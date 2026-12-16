<?php

declare(strict_types=1);

/**
 * Server-rendered question detail page from ReadProjection with zero JS required (UI-002).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var \QuestionAnswer\Contracts\Content\ReadProjection $projection
 * @var \QuestionAnswer\Contracts\Rendering\SafeHtml $projectedHtml
 * @var string $feedUrl
 * @var string $feedLabel
 * @var int $answerCount
 * @var int $score
 * @var list<string> $topics
 */
?>
<section aria-label="<?= $e->attr($projection->document->title) ?>">
<nav aria-label="Breadcrumb">
<a href="<?= $e->url($feedUrl) ?>"><?= $e->html($feedLabel) ?></a>
</nav>
<div class="qa-question-body" dir="auto">
<?= $projectedHtml->toString() ?>
</div>
<p class="qa-question-meta">
<span>Asked by <?= $e->html($projection->document->authorName) ?></span>
<span><?= $e->html((string) $answerCount) ?> answers</span>
<span><?= $e->html((string) $score) ?> votes</span>
<time datetime="<?= $e->attr($projection->document->updatedAt) ?>"><?= $e->html($projection->document->updatedAt) ?></time>
</p>
<?php if ($topics !== []) : ?>
<ul class="qa-topic-list">
<?php foreach ($topics as $topic) : ?>
<li class="qa-topic-chip"><?= $e->html($topic) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</section>
