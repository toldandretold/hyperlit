import { test, expect } from '../../fixtures/navigation.fixture.js';
import { plantSpaSentinel, spaSentinelSurvived } from '../../helpers/spaTour.js';

test.describe('Reader → User transition', () => {
  test('navigates from reader to user page via userButton → My Books', async ({ page, spa }) => {
    const bookSlug = process.env.E2E_READER_BOOK;
    test.skip(!bookSlug, 'E2E_READER_BOOK not set');

    // Start on reader page
    await page.goto(`/${bookSlug}`);
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('reader');
    // Baseline: the flag must START false, or the after-check below proves nothing.
    expect((await spa.getGlobals(page)).isUserPage).toBe(false);

    // A full page load wipes this token; an SPA transition keeps it. Without it,
    // a silent fallback to a full reload would pass every check below.
    await plantSpaSentinel(page);

    // Navigate to user page via userButton → My Books
    await spa.navigateToUserPage(page);
    await spa.waitForTransition(page);
    expect(await spaSentinelSurvived(page), 'transition fell back to a full page load').toBe(true);

    // Verify we're on user page
    expect(await spa.getStructure(page)).toBe('user');

    // Health check
    const health = await spa.healthCheck(page);
    spa.assertHealthy(health);

    // Registry health check
    await spa.assertRegistryHealthy(page, 'user');

    // Globals should reflect user page
    const globals = await spa.getGlobals(page);
    expect(globals.isUserPage).toBe(true);

    // No console errors
    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });
});
