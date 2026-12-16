<?php

declare(strict_types=1);

/**
 * Server-rendered site browse navigation for Topics, Recent, and Unanswered (UI-004).
 *
 * Works without JavaScript, preserves the active locale prefix and optional search query
 * across links, and exposes distinguishable accessible names and aria-current="page".
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(), $e->attr(),
 * or $e->url(). Zero inline scripts or styles (SEC-C-03).
 *
 * @var \QuestionAnswer\Contracts\Rendering\Escaper $e
 * @var string $navLabel
 * @var list<array{id: string, label: string, href: string, active: bool}> $links
 */
?>
<nav class="qa-browse-nav" aria-label="<?= $e->attr($navLabel) ?>">
<ul class="qa-browse-nav-list">
<?php foreach ($links as $link) : ?>
<li class="qa-browse-nav-item">
<a class="qa-browse-nav-link" href="<?= $e->url($link['href']) ?>"<?php if ($link['active']) : ?> aria-current="page"<?php endif; ?>><?= $e->html($link['label']) ?></a>
</li>
<?php endforeach; ?>
</ul>
</nav>
