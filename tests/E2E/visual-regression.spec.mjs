/**
 * Playwright visual regression and asset budget suite (UI-008).
 *
 * Verifies compressed JS (<= 30 KB), CSS (<= 20 KB), and default page (<= 100 KB) budgets
 * and checks visual layout invariants on the approved feed, question page, and admin shell
 * baselines across desktop and mobile viewports.
 */
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { test, expect } from '@playwright/test';

const ROOT = path.resolve(import.meta.dirname, '..', '..');
const ASSETS_DIR = path.join(ROOT, 'public', 'assets');
const BASELINES_DIR = path.join(ROOT, 'tests', 'Fixtures', 'visual-baselines');
const APP_CSS = fs.readFileSync(path.join(ASSETS_DIR, 'app.css'), 'utf8');

const MAX_JS_BYTES = 30720;
const MAX_CSS_BYTES = 20480;
const MAX_PAGE_BYTES = 102400;

function gzipSize(content) {
  return zlib.gzipSync(Buffer.from(content, 'utf8'), { level: 9 }).length;
}

function inlineStylesheet(html) {
  return html.replace(
    '<link rel="stylesheet" href="/assets/app.css">',
    `<style>${APP_CSS}</style>`,
  );
}

test('compressed initial JS, CSS, and default text pages stay within budgets', () => {
  const entries = fs.readdirSync(ASSETS_DIR);
  const cssBytes = entries
    .filter((f) => f.endsWith('.css'))
    .reduce((sum, f) => sum + gzipSize(fs.readFileSync(path.join(ASSETS_DIR, f), 'utf8')), 0);
  const jsBytes = entries
    .filter((f) => f.endsWith('.js') && f !== 'sw.js')
    .reduce((sum, f) => sum + gzipSize(fs.readFileSync(path.join(ASSETS_DIR, f), 'utf8')), 0);

  expect(cssBytes).toBeLessThanOrEqual(MAX_CSS_BYTES);
  expect(jsBytes).toBeLessThanOrEqual(MAX_JS_BYTES);

  for (const file of ['feed.html', 'question-page.html']) {
    const html = fs.readFileSync(path.join(BASELINES_DIR, file), 'utf8');
    expect(gzipSize(html) + cssBytes + jsBytes).toBeLessThanOrEqual(MAX_PAGE_BYTES);
  }
});

for (const baseline of ['feed.html', 'question-page.html', 'admin-shell.html']) {
  test(`visual baseline renders cleanly without horizontal overflow: ${baseline}`, async ({ page }) => {
    const html = inlineStylesheet(fs.readFileSync(path.join(BASELINES_DIR, baseline), 'utf8'));
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.setContent(html, { waitUntil: 'load' });

    const overflowDesktop = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    expect(overflowDesktop).toBe(false);
    await expect(page.locator('main#main-content')).toBeVisible();
    await expect(page.locator('h1')).toBeVisible();

    await page.setViewportSize({ width: 390, height: 844 });
    const overflowMobile = await page.evaluate(
      () => document.documentElement.scrollWidth > document.documentElement.clientWidth,
    );
    expect(overflowMobile).toBe(false);
  });
}
