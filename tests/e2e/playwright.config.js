// @ts-check
import { defineConfig } from '@playwright/test';
import { resolve } from 'path';
import { readFileSync } from 'fs';

// Load .env.e2e manually (avoids dotenv dependency)
try {
  const envPath = resolve(import.meta.dirname, '.env.e2e');
  const envContent = readFileSync(envPath, 'utf-8');
  for (const line of envContent.split('\n')) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) continue;
    const eqIdx = trimmed.indexOf('=');
    if (eqIdx === -1) continue;
    const key = trimmed.slice(0, eqIdx).trim();
    const value = trimmed.slice(eqIdx + 1).trim();
    if (!process.env[key]) process.env[key] = value;
  }
} catch {
  // .env.e2e not found — rely on actual env vars
}

export default defineConfig({
  testDir: './specs',
  // Pages-mode sweep hygiene: when E2E_READING_MODE=paginated, clear the
  // uploaded reading_mode preference from the shared e2e user afterwards.
  // No-ops on normal runs (the teardown checks the env var itself).
  globalTeardown: resolve(import.meta.dirname, 'fixtures/readingMode.teardown.js'),
  fullyParallel: false,        // SPA tests are stateful — run serially
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  workers: 1,                  // Serial execution
  reporter: [
    ['html', { outputFolder: 'report', open: 'never' }],
    // Prints every skipped test grouped by reason at the end of the run, plus
    // what deliberately ISN'T in this run. A green run with silent skips was
    // indistinguishable from full coverage — this makes the holes visible.
    ['./reporters/skipSummary.js'],
  ],
  outputDir: 'test-results',

  use: {
    baseURL: process.env.E2E_BASE_URL || 'http://localhost:8000',
    // Playwright's defaults for these are 0 = WAIT FOREVER, so any action that
    // never becomes actionable eats the whole test budget and reports only
    // "Test timeout of Nms exceeded" — the cause is buried in the call log and
    // the run loses minutes per failure. A panel that opened off the bottom of
    // the screen cost 300s and named nothing (notifications.spec, 2026-09-30).
    // Bounded, a stuck action fails in 30s saying WHY ("element is outside of
    // the viewport", "intercepts pointer events"). Both are far above anything
    // a healthy run needs — this is a diagnosability floor, not a deadline.
    actionTimeout: 30_000,
    navigationTimeout: 60_000,
    // Herd serves hyperlit.test over https with a locally-signed cert. Chrome
    // trusts it via the macOS keychain, but Playwright's Node-side request
    // context does not — API calls in specs die on TLS without this.
    ignoreHTTPSErrors: true,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    video: 'on-first-retry',
    // Slow each action down so a --headed run is watchable. Defaults to 0 (no delay),
    // so normal/CI runs are unaffected. Usage: E2E_SLOWMO=800 npm run test:e2e:headed
    launchOptions: {
      slowMo: Number(process.env.E2E_SLOWMO) || 0,
      // Resolve *.test inside the browser, bypassing system DNS. Herd's dnsmasq
      // can wedge into a state where it answers A but silently DROPS AAAA for
      // .test names; macOS then stalls 2-30s per resolution waiting for the
      // missing answer, which turned every page.goto into a multi-second wait
      // and failed 10+ specs on 30s test timeouts (2026-08-26 run). The suite
      // only ever targets the local machine, so pin it and stay deterministic.
      args: ['--host-resolver-rules=MAP *.test 127.0.0.1'],
    },
  },

  projects: [
    // Auth setup — runs first, saves session state
    {
      name: 'setup',
      testMatch: /auth\.setup\.js/,
      testDir: './fixtures',
    },
    // All non-mobile specs use the authenticated session.
    {
      name: 'chromium',
      // mobile/ runs under mobile-chromium; stripe/ and security/ get their own
      // projects below (own accounts, no stored session). setup/ is a seeding
      // script (npm run test:e2e:seed-crossbook) and performance/ measures a
      // PRODUCTION build (npm run test:perf) — neither is a regression test
      // against the Vite dev server, so neither is in the default run.
      testIgnore: /specs\/(mobile|tablet|stripe|security|setup|performance)\//,
      use: {
        browserName: 'chromium',
        storageState: resolve(import.meta.dirname, 'fixtures/.auth-state.json'),
      },
      dependencies: ['setup'],
    },
    // Mobile emulation (touch + phone viewport) for touch-gesture specs under
    // specs/mobile/. storageState is viewport-independent, so it reuses the same
    // desktop auth. Real touch input is driven via CDP (Input.dispatchTouchEvent)
    // inside the specs — synthetic events don't trigger the native scroll these
    // guard against.
    {
      name: 'mobile-chromium',
      testMatch: /specs\/mobile\/.*\.spec\.js/,
      use: {
        browserName: 'chromium',
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
        storageState: resolve(import.meta.dirname, 'fixtures/.auth-state.json'),
      },
      dependencies: ['setup'],
    },
    // Tablet (iPad-shaped) touch: the width band neither the phone projects (≤400px, where the
    // scroller is already full-width) nor desktop (mouse wheel) can see — dead side margins and
    // the clipped homepage header both lived only here. Portrait + landscape.
    {
      name: 'tablet-touch',
      testMatch: /specs\/tablet\/.*\.spec\.js/,
      use: {
        browserName: 'chromium',
        viewport: { width: 834, height: 1194 },
        hasTouch: true,
        isMobile: true,
        storageState: resolve(import.meta.dirname, 'fixtures/.auth-state.json'),
      },
      dependencies: ['setup'],
    },
    {
      name: 'tablet-touch-landscape',
      testMatch: /specs\/tablet\/.*\.spec\.js/,
      use: {
        browserName: 'chromium',
        viewport: { width: 1194, height: 834 },
        hasTouch: true,
        isMobile: true,
        storageState: resolve(import.meta.dirname, 'fixtures/.auth-state.json'),
      },
      dependencies: ['setup'],
    },
    // Billing: Stripe webhook/checkout + spend gates + translation billing.
    // Every spec provisions throwaway accounts via browser.newContext(), so no
    // stored session and no dependency on the auth setup. checkout-ui drives
    // Stripe's real TEST-mode hosted page; translation-billing drains its job
    // on a private queue (translation-e2e) that the dev:all TRAN worker never
    // listens to. spend-live stays gated behind RUN_LIVE_SPEND (real spend).
    {
      name: 'billing',
      testDir: './specs/stripe',
      timeout: 90_000,
      use: { browserName: 'chromium' },
    },
    // Security PoCs (stored XSS): attacker + anonymous victim contexts, own
    // accounts. (playwright.security.config.js still runs it standalone.)
    {
      name: 'security',
      testDir: './specs/security',
      timeout: 60_000,
      use: { browserName: 'chromium' },
    },
    // The scroll-restore suite additionally runs under phone emulation — the
    // reported glitch class is mobile return-to-page. Desktop coverage comes
    // from the plain 'chromium' project (the folder is not excluded there).
    {
      name: 'scroll-restore-mobile',
      testMatch: /specs\/scroll-restore\/.*\.spec\.js/,
      use: {
        browserName: 'chromium',
        viewport: { width: 390, height: 844 },
        hasTouch: true,
        isMobile: true,
        storageState: resolve(import.meta.dirname, 'fixtures/.auth-state.json'),
      },
      dependencies: ['setup'],
    },
    // Side tools, NOT regression tests: the cross-book fixture seeder
    // (specs/setup) and production-build measurements (specs/performance).
    // Present only when E2E_TOOLS=1 so a plain `npm run test:e2e` never runs
    // them. Entry points: npm run test:e2e:seed-crossbook / test:perf.
    ...(process.env.E2E_TOOLS ? [{
      name: 'tools',
      testMatch: /specs\/(setup|performance)\/.*\.spec\.js/,
      use: {
        browserName: /** @type {const} */ ('chromium'),
        storageState: resolve(import.meta.dirname, 'fixtures/.auth-state.json'),
      },
      dependencies: ['setup'],
    }] : []),
  ],
});
