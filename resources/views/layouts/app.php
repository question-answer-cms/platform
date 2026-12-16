<?php

declare(strict_types=1);

/**
 * Mobile-first server-rendered application shell (UI-001).
 *
 * Restricted PHP dialect (CORE-008): every output passes through $e->html(),
 * $e->attr(), $e->url(), or SafeHtml::toString(). No inline styles or scripts
 * (CSP-safe per SEC-C-03).
 *
 * @var \QuestionAnswer\Core\Rendering\ContextualEscaper $e
 * @var string $locale
 * @var string $dir
 * @var string $theme
 * @var string $title
 * @var string $siteName
 * @var string $canonicalUrl
 * @var string $stylesheetUrl
 * @var string $skipLabel
 * @var string $primaryNavLabel
 * @var string $mobileNavLabel
 * @var list<array{label: string, href: string, active: bool}> $navItems
 * @var \QuestionAnswer\Contracts\Rendering\SafeHtml $content
 * @var string $footerText
 */
?>
<!doctype html>
<html lang="<?= $e->attr($locale) ?>" dir="<?= $e->attr($dir) ?>" data-theme="<?= $e->attr($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= $e->html($title) ?></title>
<link rel="canonical" href="<?= $e->url($canonicalUrl) ?>">
<link rel="stylesheet" href="<?= $e->url($stylesheetUrl) ?>">
</head>
<body>
<a class="qa-skip-link" href="#main-content"><?= $e->html($skipLabel) ?></a>
<div class="qa-shell">
<header class="qa-header">
<a class="qa-brand" href="/"><?= $e->html($siteName) ?></a>
</header>
<div class="qa-body">
<aside class="qa-sidebar">
<nav aria-label="<?= $e->attr($primaryNavLabel) ?>">
<ul class="qa-nav-list">
<?php foreach ($navItems as $item) : ?>
<li><a class="qa-nav-link" href="<?= $e->url($item['href']) ?>"<?php if ($item['active']) : ?> aria-current="page"<?php endif; ?>><?= $e->html($item['label']) ?></a></li>
<?php endforeach; ?>
</ul>
</nav>
</aside>
<main id="main-content" class="qa-main" tabindex="-1">
<div class="qa-main-inner">
<?= $content->toString() ?>
</div>
</main>
</div>
<footer class="qa-footer">
<p><?= $e->html($footerText) ?></p>
</footer>
<nav class="qa-bottom-nav" aria-label="<?= $e->attr($mobileNavLabel) ?>">
<ul class="qa-bottom-nav-list">
<?php foreach ($navItems as $item) : ?>
<li><a class="qa-bottom-nav-link" href="<?= $e->url($item['href']) ?>"<?php if ($item['active']) : ?> aria-current="page"<?php endif; ?>><?= $e->html($item['label']) ?></a></li>
<?php endforeach; ?>
</ul>
</nav>
</div>
</body>
</html>
