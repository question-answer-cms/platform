<?php

declare(strict_types=1);

/**
 * Server-rendered nested Q&A thread (question, answer, clarification, reply) with
 * visual indentation capped at 3 levels and "Show more" for deeper branches (UI-003).
 *
 * Works without JavaScript; progressive JS enhances collapse toggles and reply focus.
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(), $e->attr(),
 * $e->url(), or SafeHtml::toString(). Zero inline styles or scripts (SEC-C-03).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $threadHeading
 * @var list<array{
 *   id: string,
 *   type: string,
 *   depth: int,
 *   authorName: string,
 *   createdAt: string,
 *   locale: string,
 *   bodyHtml: \QuestionAnswer\Contracts\Rendering\SafeHtml,
 *   permalinkUrl: string,
 *   replyUrl: string|null,
 *   replyLabel: string,
 *   continueThreadUrl: string|null,
 *   continueThreadLabel: string|null,
 *   childBranchId: string|null,
 *   hiddenRepliesLabel: string|null,
 *   collapseLabel: string|null,
 *   status: string,
 *   placeholderText: string|null,
 *   accepted: bool
 * }> $nodes
 */
?>
<section class="qa-thread" aria-labelledby="qa-thread-heading">
<h2 id="qa-thread-heading"><?= $e->html($threadHeading) ?></h2>
<ol class="qa-thread-list">
<?php foreach ($nodes as $node) : ?>
<?php $visualDepth = $node['depth'] > 3 ? 3 : ($node['depth'] < 0 ? 0 : $node['depth']); ?>
<li class="qa-thread-item" data-node-type="<?= $e->attr($node['type']) ?>" data-depth="<?= $e->attr((string) $visualDepth) ?>" data-true-depth="<?= $e->attr((string) $node['depth']) ?>">
<article class="qa-thread-node<?php if ($node['accepted']) : ?> qa-thread-node-accepted<?php endif; ?>" lang="<?= $e->attr($node['locale']) ?>">
<header class="qa-thread-node-header">
<h3 id="node-<?= $e->attr($node['id']) ?>" class="qa-thread-node-heading" tabindex="-1">
<span class="qa-thread-badge"><?= $e->html($node['type']) ?></span>
<span class="qa-thread-author"><?= $e->html($node['authorName']) ?></span>
<?php if ($node['accepted']) : ?>
<span class="qa-thread-accepted">Accepted</span>
<?php endif; ?>
</h3>
<time datetime="<?= $e->attr($node['createdAt']) ?>"><?= $e->html($node['createdAt']) ?></time>
<a class="qa-thread-permalink" href="<?= $e->url($node['permalinkUrl']) ?>">Permalink</a>
</header>
<?php if ($node['status'] === 'moderated' || $node['status'] === 'deleted') : ?>
<p class="qa-thread-placeholder"><?= $e->html($node['placeholderText'] ?? 'This entry is no longer visible.') ?></p>
<?php else : ?>
<?php $bodyHtml = $node['bodyHtml']; ?>
<div class="qa-thread-body" dir="auto">
<?= $bodyHtml->toString() ?>
</div>
<?php endif; ?>
<footer class="qa-thread-actions">
<?php if ($node['replyUrl'] !== null && $node['status'] === 'published') : ?>
<a class="qa-thread-reply-link" href="<?= $e->url($node['replyUrl']) ?>" data-reply-parent="<?= $e->attr($node['id']) ?>" data-reply-author="<?= $e->attr($node['authorName']) ?>"><?= $e->html($node['replyLabel']) ?></a>
<?php endif; ?>
<?php if ($node['childBranchId'] !== null) : ?>
<button type="button" class="qa-thread-toggle" aria-expanded="true" aria-controls="<?= $e->attr($node['childBranchId']) ?>" data-collapse-label="<?= $e->attr($node['collapseLabel'] ?? 'Hide replies') ?>" data-hidden-label="<?= $e->attr($node['hiddenRepliesLabel'] ?? 'Replies hidden') ?>"><?= $e->html($node['collapseLabel'] ?? 'Hide replies') ?></button>
<?php endif; ?>
</footer>
<?php if ($node['depth'] >= 3 && $node['continueThreadUrl'] !== null) : ?>
<p class="qa-thread-continue-wrap">
<a class="qa-thread-continue" href="<?= $e->url($node['continueThreadUrl']) ?>"><?= $e->html($node['continueThreadLabel'] ?? 'Show more') ?></a>
</p>
<?php endif; ?>
</article>
</li>
<?php endforeach; ?>
</ol>
<p class="qa-thread-live" role="status" aria-live="polite" aria-atomic="true"></p>
</section>
