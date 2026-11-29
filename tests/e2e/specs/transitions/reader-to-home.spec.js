import { test, expect } from '../../fixtures/navigation.fixture.js';
import { plantSpaSentinel, spaSentinelSurvived } from '../../helpers/spaTour.js';

test.describe('Reader → Home transition', () => {
  test('navigates from reader to home via logo nav', async ({ page, spa }) => {
    const bookSlug = process.env.E2E_READER_BOOK;
    test.skip(!bookSlug, 'E2E_READER_BOOK not set');

    // Start on reader page
    await page.goto(`/${bookSlug}`);
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('reader');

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
