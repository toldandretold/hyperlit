import { test, expect } from '../../fixtures/navigation.fixture.js';
import { plantSpaSentinel, spaSentinelSurvived } from '../../helpers/spaTour.js';

test.describe('User → Home transition', () => {
  test('navigates from user page to home via logo nav', async ({ page, spa }) => {
    const username = process.env.E2E_TEST_USERNAME;
    test.skip(!username, 'E2E_TEST_USERNAME not set');

    // Start on user page
    await page.goto(`/u/${username}`);
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('user');
    // Open the Library feed first. The user page is a deferred hero: until a feed
    // is shown there is no lazyLoader, hence no SPA link interceptor, and header
    // links navigate NATIVELY — accepted design (see enterReaderViaMapDot in
    // helpers/spaTour.js). With the feed open, the logo-nav home link must SPA-route.
    await spa.openHomeFeed(page);

    // Baseline: the flag must START true, or the reset asserted below proves nothing.
    expect((await spa.getGlobals(page)).isUserPage).toBe(true);

    // A full page load wipes this token; an SPA transition keeps it. Without it,
    // a silent fallback to a full reload would pass every check below.
    await plantSpaSentinel(page);

    // Navigate home via logo nav menu → home button
    await spa.navigateToHome(page);
    await spa.waitForTransition(page);
    expect(await spaSentinelSurvived(page), 'transition fell back to a full page load').toBe(true);

    // Verify we're on home
    expect(await spa.getStructure(page)).toBe('home');

    // Health check
    const health = await spa.healthCheck(page);
    spa.assertHealthy(health);

    // Registry health check
    await spa.assertRegistryHealthy(page, 'home');

    // Globals should reflect home page
    const globals = await spa.getGlobals(page);
    expect(globals.isUserPage).toBe(false);

    // No console errors
    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });
});
