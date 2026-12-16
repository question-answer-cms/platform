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
 * @var string|null $canonicalUrl
 * @var string|null $robotsContent
 * @var string $stylesheetUrl
 * @var string $skipLabel
 * @var string $primaryNavLabel
 * @var string $mobileNavLabel
 * @var list<array{label: string, href: string, active: bool}> $navItems
 * @var \QuestionAnswer\Contracts\Rendering\SafeHtml $content
 * @var string $footerText
 * @var string|null $homeUrl
 * @var list<\QuestionAnswer\Modules\Web\HreflangLink>|null $hreflangLinks
 * @var list<\QuestionAnswer\Modules\Web\LanguageSwitchOption>|null $languageSwitcher
 * @var string|null $languageSwitcherLabel
 * @var array<string, mixed>|null $jsonLdGraph
 * @var string|null $markdownAlternateUrl
 * @var string|null $llmsTxtUrl
 * @var string|null $atomFeedUrl
 * @var string|null $atomFeedTitle
 * @var string|null $jsonFeedUrl
 * @var string|null $jsonFeedTitle
 * @var string|null $manifestUrl
 * @var string|null $themeColor
 * @var bool|null $enablePwa
 */
?>
<!doctype html>
<html lang="<?= $e->attr($locale) ?>" dir="<?= $e->attr($dir) ?>" data-theme="<?= $e->attr($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= $e->html($title) ?></title>
<?php if (isset($robotsContent) && $robotsContent !== '') : ?>
<meta name="robots" content="<?= $e->attr($robotsContent) ?>">
<?php endif; ?>
<?php if (isset($canonicalUrl) && $canonicalUrl !== '') : ?>
<link rel="canonical" href="<?= $e->url($canonicalUrl) ?>">
<?php endif; ?>
<?php if (isset($hreflangLinks)) : ?>
<?php foreach ($hreflangLinks as $alternate) : ?>
<link rel="alternate" hreflang="<?= $e->attr($alternate->hreflang) ?>" href="<?= $e->url($alternate->href) ?>">
<?php endforeach; ?>
<?php endif; ?>
<?php if (isset($atomFeedUrl) && $atomFeedUrl !== '') : ?>
<link rel="alternate" type="application/atom+xml" title="<?= $e->attr($atomFeedTitle ?? 'Atom Feed') ?>" href="<?= $e->url($atomFeedUrl) ?>">
<?php endif; ?>
<?php if (isset($jsonFeedUrl) && $jsonFeedUrl !== '') : ?>
<link rel="alternate" type="application/feed+json" title="<?= $e->attr($jsonFeedTitle ?? 'JSON Feed') ?>" href="<?= $e->url($jsonFeedUrl) ?>">
<?php endif; ?>
<?php if (isset($markdownAlternateUrl) && $markdownAlternateUrl !== '') : ?>
<link rel="alternate" type="text/markdown" href="<?= $e->url($markdownAlternateUrl) ?>">
<?php endif; ?>
<?php if (isset($llmsTxtUrl) && $llmsTxtUrl !== '') : ?>
<link rel="describedby" href="<?= $e->url($llmsTxtUrl) ?>">
<?php endif; ?>
<?php if (isset($manifestUrl) && $manifestUrl !== '') : ?>
<link rel="manifest" href="<?= $e->url($manifestUrl) ?>">
<?php endif; ?>
<?php if (isset($themeColor) && $themeColor !== '') : ?>
<meta name="theme-color" content="<?= $e->attr($themeColor) ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= $e->url($stylesheetUrl) ?>">
<?php if (isset($enablePwa) && $enablePwa === true) : ?>
<script src="/assets/pwa-register.js" defer></script>
<?php endif; ?>
<?php if (isset($jsonLdGraph) && $jsonLdGraph !== []) : ?>
<script type="application/ld+json"><?= $e->jsonLd($jsonLdGraph) ?></script>
<?php endif; ?>
</head>
<body>
<a class="qa-skip-link" href="#main-content"><?= $e->html($skipLabel) ?></a>
<div class="qa-shell">
<header class="qa-header">
<a class="qa-brand" href="<?= $e->url($homeUrl ?? '/') ?>"><?= $e->html($siteName) ?></a>
<?php if (isset($languageSwitcher) && $languageSwitcher !== []) : ?>
<nav class="qa-lang-switcher" aria-label="<?= $e->attr($languageSwitcherLabel ?? 'Language') ?>">
<ul class="qa-lang-list">
<?php foreach ($languageSwitcher as $option) : ?>
<li><a class="qa-lang-link" href="<?= $e->url($option->href) ?>" hreflang="<?= $e->attr($option->locale) ?>" lang="<?= $e->attr($option->locale) ?>"<?php if ($option->active) : ?> aria-current="true"<?php endif; ?>><?= $e->html($option->label) ?></a></li>
<?php endforeach; ?>
</ul>
</nav>
<?php endif; ?>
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
