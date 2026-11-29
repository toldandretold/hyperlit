import { test, expect } from '../../fixtures/navigation.fixture.js';
import { plantSpaSentinel, spaSentinelSurvived } from '../../helpers/spaTour.js';

test.describe('Home → User transition', () => {
  test('navigates from home to user page via userButton → My Books', async ({ page, spa }) => {
    // Start on home page
    await page.goto('/');
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('home');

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
