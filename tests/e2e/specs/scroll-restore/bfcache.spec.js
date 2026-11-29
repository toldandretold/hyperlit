import { test, expect } from '../../fixtures/navigation.fixture.js';
import {
  setupImageBookScenario,
  nodeTop,
} from './scenario.js';
import {
  snapshotForensics,
  analyzeSettle,
  attachForensicsOnFailure,
} from '../../helpers/scrollForensics.js';

/**
 * BACK-NAVIGATION restore — full-page back/forward to a book you were reading.
 *
 * Real traversal: goto('/') then goBack(). If the browser serves the page from
 * bfcache (pageshow.persisted === true) the app must NOT re-run any scroll
 * restore — zero scroll-writes after pageshow, marker pixel-exact. If it falls
 * back to a fresh load, the fresh-resume contract applies: marker back within
 * tolerance, bounded shake. The branch that ran is recorded as a test
 * annotation.
 *
 * WHAT THIS CAN'T REACH (measured 2026-11-29, Page.backForwardCacheNotUsed):
 * under Playwright the frozen branch never runs — Chromium reports
 * BackForwardCacheDisabledForDelegate (the automation delegate disables bfcache
 * even with --disable-back-forward-cache removed) AND the app's reader pages
 * carry Cache-Control: no-store (MainResourceHasCacheControlNoStore). So in
 * this suite it exercises the full-navigation fresh-load back path; the frozen
 * contract is kept for a browser that does engage bfcache. The former CDP
 * freeze/thaw arm (Page.setWebLifecycleState) was a silent no-op on this
 * Chromium and only ever skipped, so it was removed.
 */

const TOP_TOLERANCE_PX = 170;
const BF_EXACT_TOLERANCE_PX = 30; // frozen pages must not move at all

test.use({ serviceWorkers: 'block' });


test.describe('scroll-restore: bfcache', () => {
  test.setTimeout(300_000);
  test.afterEach(attachForensicsOnFailure);

  test('real traversal back to the book restores position without shaking', async ({ page, spa }, testInfo) => {
    test.skip(process.env.E2E_READING_MODE === 'paginated', 'asserts scroll-mode scrollTop mechanics');
    // A full-navigation fresh-load resume is viewport-independent; the mobile
    // glitch class is covered by the mobile runs of fresh-resume / reload / curtain.
    test.skip(testInfo.project.name === 'scroll-restore-mobile', 'viewport-independent (desktop run covers it)');

    const { markerId, throttle } = await setupImageBookScenario(page, spa, {});
    const setupMarkerTop = await nodeTop(page, markerId);

    await page.goto('/');
    await page.waitForLoadState('networkidle');
    // bfcache restores fire pageshow, not load — goBack can look like a
    // navigation that "never finishes loading", so swallow its timeout.
    await page.goBack({ timeout: 20_000 }).catch(() => {});
    await page.waitForLoadState('domcontentloaded', { timeout: 5_000 }).catch(() => {});
    await page.waitForTimeout(1800);

    const snap = await snapshotForensics(page);
    const analysis = analyzeSettle(snap);
    // The last pageshow with persisted=true marks a genuine bfcache hit.
    const pageShows = snap.events.filter((e) => e.type === 'pageshow');
    const persistedHit = pageShows.some((e) => e.persisted);
    testInfo.annotations.push({ type: 'bfcache-branch', description: persistedHit ? 'frozen (persisted)' : 'fresh load' });

    const markerTopNow = await nodeTop(page, markerId);
    expect(markerTopNow, 'marker back in the DOM').not.toBeNull();

    if (persistedHit) {
      const lastShow = pageShows.filter((e) => e.persisted).pop();
      const writesAfter = snap.trace.filter((e) => e.kind === 'scroll-write' && e.t > lastShow.t);
      expect(
        writesAfter.length,
        `bfcache hit: no scroll-writes after pageshow (got ${writesAfter.map((w) => w.reason || w.via).join(', ')})`
      ).toBe(0);
      expect(
        Math.abs(markerTopNow - setupMarkerTop),
        `bfcache hit: pixel-exact marker (${setupMarkerTop} → ${markerTopNow})`
      ).toBeLessThan(BF_EXACT_TOLERANCE_PX);
    } else {
      expect(
        Math.abs(markerTopNow - setupMarkerTop),
        `fresh-load fallback: marker near setup position (${setupMarkerTop} → ${markerTopNow})`
      ).toBeLessThan(TOP_TOLERANCE_PX);
      expect(
        analysis.reversals,
        `fresh-load fallback: post-overlay reversals=${analysis.reversals}`
      ).toBeLessThanOrEqual(1);
    }

    await throttle.unroute();
  });
});
