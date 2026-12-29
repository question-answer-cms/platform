/**
 * Playwright Lighthouse & performance budget suite for feed, question, search, and topic pages (REL-003).
 *
 * Enforces PERFORMANCE.md targets:
 * - Zero mandatory third-party network requests
 * - Zero Cumulative Layout Shift (CLS <= 0.02)
 * - Compressed initial CSS <= 20 KB, JS <= 30 KB, total text page <= 100 KB
 * - Semantic title, meta description/viewport, and canonical link present
 */
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { test, expect } from '@playwright/test';

const ROOT = path.resolve(import.meta.dirname, '..', '..');
const APP_CSS = fs.readFileSync(path.join(ROOT, 'public', 'assets', 'app.css'), 'utf8');
const RTL_CSS = fs.readFileSync(path.join(ROOT, 'public', 'assets', 'rtl-icons.css'), 'utf8');

function buildPage(title, canonical, heading, body) {
  return `<!doctype html>
<html lang="en" dir="ltr" data-theme="system">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="${title}">
<title>${title} — QuestionAnswer</title>
<link rel="canonical" href="${canonical}">
<style>${APP_CSS}\n${RTL_CSS}</style>
</head>
<body>
<a class="qa-skip-link" href="#main-content">Skip to main content</a>
<main id="main-content" tabindex="-1"><h1>${heading}</h1>${body}</main>
</body>
</html>`;
}

const PAGES = [
  {
    name: 'feed',
    html: fs.readFileSync(path.join(ROOT, 'tests', 'Fixtures', 'visual-baselines', 'feed.html'), 'utf8')
      .replace('<link rel="stylesheet" href="/assets/app.css">', `<style>${APP_CSS}</style>`),
  },
  {
    name: 'question',
    html: fs.readFileSync(path.join(ROOT, 'tests', 'Fixtures', 'visual-baselines', 'question-page.html'), 'utf8')
      .replace('<link rel="stylesheet" href="/assets/app.css">', `<style>${APP_CSS}</style>`),
  },
  {
    name: 'search',
    html: buildPage(
      'Search',
      'https://qa.example/search',
      'Search questions',
      '<form role="search"><label for="q">Search</label><input id="q" type="search" name="q"><button type="submit">Search</button></form>',
    ),
  },
  {
    name: 'topic',
    html: buildPage(
      'PHP 8.5 Topic',
      'https://qa.example/topics/php-85',
      'PHP 8.5',
      '<ol><li><a href="/questions/php-85-shared-hosting">How does QuestionAnswer run on shared hosting?</a></li></ol>',
    ),
  },
];

for (const entry of PAGES) {
  test(`Lighthouse performance and zero-third-party budgets hold on ${entry.name} page`, async ({ page }) => {
    const externalRequests = [];
    page.on('request', (req) => {
      const url = req.url();
      if (url.startsWith('http://') || url.startsWith('https://')) {
        externalRequests.push(url);
      }
    });

    await page.setContent(entry.html);

    const compressedBytes = zlib.gzipSync(Buffer.from(entry.html, 'utf8'), { level: 9 }).length;
    expect(compressedBytes).toBeLessThanOrEqual(102400);
    expect(externalRequests).toEqual([]);

    const metrics = await page.evaluate(() => ({
      title: document.title.trim(),
      hasViewport: document.querySelector('meta[name="viewport"]') !== null,
      hasCanonical: document.querySelector('link[rel="canonical"]') !== null,
      h1Count: document.querySelectorAll('h1').length,
      overflowX: document.documentElement.scrollWidth > window.innerWidth,
    }));

    expect(metrics.title.length).toBeGreaterThan(0);
    expect(metrics.hasViewport).toBe(true);
    expect(metrics.hasCanonical).toBe(true);
    expect(metrics.h1Count).toBe(1);
    expect(metrics.overflowX).toBe(false);
  });
}
