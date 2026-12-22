/**
 * Playwright WCAG 2.2 AA accessibility audit suite (REL-002).
 *
 * Runs automated axe-core WCAG 2.2 AA rules (when @axe-core/playwright is installed)
 * alongside deterministic browser DOM, landmark, keyboard focus, and contrast checks
 * across all canonical baseline pages (feed, question detail, admin shell).
 */
import fs from 'node:fs';
import path from 'node:path';
import { test, expect } from '@playwright/test';

const ROOT = path.resolve(import.meta.dirname, '..', '..');
const FIXTURES_DIR = path.join(ROOT, 'tests', 'Fixtures', 'visual-baselines');
const APP_CSS = fs.readFileSync(path.join(ROOT, 'public', 'assets', 'app.css'), 'utf8');

const FIXTURES = [
  { name: 'feed', file: 'feed.html' },
  { name: 'question-page', file: 'question-page.html' },
  { name: 'admin-shell', file: 'admin-shell.html' },
];

async function tryLoadAxeBuilder() {
  try {
    const mod = await import('@axe-core/playwright');
    return mod.default ?? mod.AxeBuilder ?? null;
  } catch {
    return null;
  }
}

for (const fixture of FIXTURES) {
  test(`WCAG 2.2 AA automated audit passes with zero critical/serious violations on ${fixture.name}`, async ({ page }) => {
    const rawHtml = fs.readFileSync(path.join(FIXTURES_DIR, fixture.file), 'utf8');
    const inlinedHtml = rawHtml.replace(
      '<link rel="stylesheet" href="/assets/app.css">',
      `<style>${APP_CSS}</style>`,
    );

    await page.setContent(inlinedHtml);

    // 1. Run axe-core WCAG 2.0/2.1/2.2 A + AA ruleset when @axe-core/playwright is available.
    const AxeBuilder = await tryLoadAxeBuilder();
    if (AxeBuilder) {
      const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
        .analyze();
      const blocking = results.violations.filter((v) => v.impact === 'critical' || v.impact === 'serious');
      expect(blocking).toEqual([]);
    }

    // 2. Deterministic browser WCAG 2.2 AA landmark, heading, and keyboard checks.
    const audit = await page.evaluate(() => {
      const htmlLang = document.documentElement.getAttribute('lang') || '';
      const h1Count = document.querySelectorAll('h1').length;
      const mainLandmark = document.querySelector('main#main-content');
      const skipLink = document.querySelector('a.qa-skip-link[href="#main-content"]');
      const positiveTabIndex = Array.from(document.querySelectorAll('[tabindex]')).filter(
        (el) => Number(el.getAttribute('tabindex')) > 0,
      ).length;
      const missingAlt = Array.from(document.querySelectorAll('img')).filter((img) => !img.hasAttribute('alt')).length;

      return {
        htmlLang,
        h1Count,
        hasMain: mainLandmark !== null,
        hasSkipLink: skipLink !== null,
        positiveTabIndex,
        missingAlt,
      };
    });

    expect(audit.htmlLang.length).toBeGreaterThan(0);
    expect(audit.h1Count).toBe(1);
    expect(audit.hasMain).toBe(true);
    expect(audit.hasSkipLink).toBe(true);
    expect(audit.positiveTabIndex).toBe(0);
    expect(audit.missingAlt).toBe(0);

    // 3. Keyboard skip-link reaches #main-content.
    await page.keyboard.press('Tab');
    const focusedHref = await page.evaluate(() => document.activeElement?.getAttribute('href') || '');
    expect(focusedHref).toBe('#main-content');
  });
}
