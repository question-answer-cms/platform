// Playwright configuration for UI-007 RTL and keyboard navigation tests.
export default {
  testDir: '.',
  testMatch: ['**/*.spec.mjs'],
  timeout: 30000,
  retries: process.env.CI ? 1 : 0,
  use: {
    headless: true,
    viewport: { width: 1280, height: 800 },
  },
  projects: [
    { name: 'desktop-ltr', use: { viewport: { width: 1280, height: 800 } } },
    { name: 'mobile-rtl', use: { viewport: { width: 320, height: 640 } } },
  ],
};
