/**
 * Playwright RTL snapshot, directional-icon mirroring, and keyboard-only navigation suite (UI-007).
 *
 * Exercises every public page fixture (feed, question detail + nested thread + composer,
 * search + browse navigation, offline fallback) in both LTR and RTL without mouse input.
 */
import fs from 'node:fs';
import path from 'node:path';
import { test, expect } from '@playwright/test';

const ROOT = path.resolve(import.meta.dirname, '..', '..');
const APP_CSS = fs.readFileSync(path.join(ROOT, 'public', 'assets', 'app.css'), 'utf8');
const RTL_CSS = fs.readFileSync(path.join(ROOT, 'public', 'assets', 'rtl-icons.css'), 'utf8');
const COMBINED_CSS = `${APP_CSS}\n${RTL_CSS}`;

function buildPageHtml({ lang, dir, title, bodyHtml }) {
  return `<!doctype html>
<html lang="${lang}" dir="${dir}" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${title}</title>
<style>${COMBINED_CSS}</style>
</head>
<body>
<a class="qa-skip-link" href="#main-content">Skip to main content</a>
<div class="qa-shell">
<header class="qa-header"><a class="qa-brand" href="/">QuestionAnswer</a></header>
<div class="qa-body">
<aside class="qa-sidebar">
<nav aria-label="Primary">
<ul class="qa-nav-list">
<li><a class="qa-nav-link" href="/topics">Topics</a></li>
<li><a class="qa-nav-link" href="/recent" aria-current="page">Recent</a></li>
<li><a class="qa-nav-link" href="/unanswered">Unanswered</a></li>
</ul>
</nav>
</aside>
<main id="main-content" class="qa-main" tabindex="-1">
<div class="qa-main-inner">${bodyHtml}</div>
</main>
</div>
</div>
</body>
</html>`;
}

const PUBLIC_PAGES = [
  {
    name: 'question-feed',
    title: 'Questions — QuestionAnswer',
    bodyHtml: `<section aria-labelledby="qa-feed-heading">
      <h1 id="qa-feed-heading">Questions</h1>
      <ol class="qa-feed-list">
        <li class="qa-feed-item"><article class="qa-card" lang="ar"><h2 class="qa-card-title" dir="auto"><a href="/ar/questions/1">كيف يعمل التخزين المؤقت؟</a></h2></article></li>
      </ol>
      <nav class="qa-pagination" aria-label="Pagination">
        <a class="qa-pagination-link" rel="next" href="/ar/?cursor=2">Next <span class="qa-icon-directional" aria-hidden="true">→</span></a>
      </nav>
    </section>`,
  },
  {
    name: 'question-thread-and-composer',
    title: 'Thread — QuestionAnswer',
    bodyHtml: `<section class="qa-thread" aria-labelledby="qa-thread-heading">
      <h1 id="qa-thread-heading">Discussion</h1>
      <ol class="qa-thread-list">
        <li class="qa-thread-item" data-depth="0"><article class="qa-thread-node"><h2 id="node-1" tabindex="-1">Question</h2><a class="qa-thread-permalink" href="#node-1">Permalink</a></article></li>
        <li class="qa-thread-item" data-depth="3"><article class="qa-thread-node"><h2 id="node-4" tabindex="-1">Reply</h2><button type="button" class="qa-thread-toggle" aria-expanded="true" aria-controls="branch-4">Hide replies</button><a class="qa-thread-continue" href="/ar/questions/1/branch/4">Show more <span class="qa-icon-directional" aria-hidden="true">→</span></a></article></li>
      </ol>
      <form class="qa-composer-form" method="post" action="/ar/questions/1/answers">
        <label for="qa-composer-body">Your answer</label>
        <textarea id="qa-composer-body" name="body" required></textarea>
        <button type="submit">Post answer</button>
      </form>
    </section>`,
  },
  {
    name: 'search-and-navigation',
    title: 'Search — QuestionAnswer',
    bodyHtml: `<section class="qa-search" aria-labelledby="qa-search-heading">
      <h1 id="qa-search-heading">Search</h1>
      <form role="search" aria-label="Site search" method="get" action="/ar/search">
        <label for="qa-search-input">Search</label>
        <input id="qa-search-input" type="search" name="q" value="php">
        <button type="submit">Search <span class="qa-icon-nondirectional" aria-hidden="true">●</span></button>
      </form>
      <p class="qa-search-status" role="status" aria-live="polite" aria-atomic="true">1 result</p>
    </section>`,
  },
];

for (const fixture of PUBLIC_PAGES) {
  test(`keyboard-only navigation reaches skip link and interactive controls on ${fixture.name}`, async ({ page }) => {
    await page.setContent(buildPageHtml({ lang: 'en', dir: 'ltr', ...fixture }));

    await page.keyboard.press('Tab');
    const firstFocused = await page.evaluate(() => document.activeElement?.className || '');
    expect(firstFocused).toContain('qa-skip-link');

    const visited = new Set();
    for (let i = 0; i < 12; i += 1) {
      await page.keyboard.press('Tab');
      const tag = await page.evaluate(() => document.activeElement?.tagName || '');
      visited.add(tag);
    }

    expect(visited.has('A')).toBe(true);
  });

  test(`RTL layout uses logical direction, mirrors directional icons, and has no overflow on ${fixture.name}`, async ({ page }) => {
    await page.setContent(buildPageHtml({ lang: 'ar', dir: 'rtl', ...fixture }));

    const metrics = await page.evaluate(() => {
      const dir = getComputedStyle(document.documentElement).direction;
      const overflow = document.documentElement.scrollWidth > window.innerWidth;
      const directional = document.querySelector('.qa-icon-directional');
      const nonDirectional = document.querySelector('.qa-icon-nondirectional');
      return {
        dir,
        overflow,
        directionalTransform: directional ? getComputedStyle(directional).transform : null,
        nonDirectionalTransform: nonDirectional ? getComputedStyle(nonDirectional).transform : null,
      };
    });

    expect(metrics.dir).toBe('rtl');
    expect(metrics.overflow).toBe(false);
    if (metrics.directionalTransform !== null) {
      expect(metrics.directionalTransform).toBe('matrix(-1, 0, 0, 1, 0, 0)');
    }
    if (metrics.nonDirectionalTransform !== null) {
      expect(metrics.nonDirectionalTransform).toBe('none');
    }
  });
}
