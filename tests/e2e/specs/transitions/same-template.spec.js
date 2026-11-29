import { test, expect } from '../../fixtures/navigation.fixture.js';
import { plantSpaSentinel, spaSentinelSurvived } from '../../helpers/spaTour.js';

test.describe('Same-template transitions', () => {
  test('reader → reader (book to book via hypercite)', async ({ page, spa }) => {
    const book1 = process.env.E2E_READER_BOOK;
    const book2 = process.env.E2E_READER_BOOK_2;
    test.skip(!book1 || !book2, 'E2E_READER_BOOK and E2E_READER_BOOK_2 not set');

    // Start on first book (which has a hypercite link to book2)
    await page.goto(`/${book1}`);
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('reader');

    // A full page load wipes this token; an SPA transition keeps it. Without it,
    // a silent fallback to a full reload would pass every check below.
    await plantSpaSentinel(page);

    // Navigate to second book via hypercite → hyperlit container → See in source text
    await spa.navigateViaHypercite(page);
    await spa.waitForTransition(page);
    expect(await spaSentinelSurvived(page), 'transition fell back to a full page load').toBe(true);

    // Still on reader — and on the SECOND book, not a re-render of the first.
    expect(await spa.getStructure(page)).toBe('reader');
    const landed = await page.evaluate(() => ({ url: location.pathname, mainId: document.querySelector('.main-content')?.id || '' }));
    expect(`${landed.url} ${landed.mainId}`, 'hypercite nav did not land on E2E_READER_BOOK_2').toContain(book2);
    expect(landed.mainId).not.toBe(book1);

    // Health check
    const health = await spa.healthCheck(page);
    spa.assertHealthy(health);

    // Registry health check
    await spa.assertRegistryHealthy(page, 'reader');

    // No console errors
    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });

  test('home → home (round-trip via reader preserves home state)', async ({ page, spa }) => {
    // Start on home page
    await page.goto('/');
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('home');

    // Snapshot listeners (compared after the round trip)
    const before = await spa.getListenerSnapshot(page);
    await plantSpaSentinel(page);

    // Go to reader and back to home
    await spa.clickFirstBookLink(page);
    await spa.waitForTransition(page);
    expect(await spa.getStructure(page)).toBe('reader');

    await spa.navigateToHome(page);
    await spa.waitForTransition(page);
    expect(await spaSentinelSurvived(page), 'transition fell back to a full page load').toBe(true);

    // Back on home
    expect(await spa.getStructure(page)).toBe('home');

    // Health check
    const health = await spa.healthCheck(page);
    spa.assertHealthy(health);

    // Registry health check
    await spa.assertRegistryHealthy(page, 'home');

    // Listener counts should be stable
    const delta = await spa.getListenerDelta(page, before);
    const docClickDelta = delta['document::click'] || 0;
    expect(docClickDelta).toBeLessThanOrEqual(2);

    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });

  test('user → user (navigate to own page again via userButton)', async ({ page, spa }) => {
    const username = process.env.E2E_TEST_USERNAME;
    test.skip(!username, 'E2E_TEST_USERNAME not set');

    // Start on user page
    await page.goto(`/u/${username}`);
    await page.waitForLoadState('networkidle');
    expect(await spa.getStructure(page)).toBe('user');

    // A full page load wipes this token; an SPA transition keeps it. Without it,
    // a silent fallback to a full reload would pass every check below.
    await plantSpaSentinel(page);

    // Navigate to own user page again via userButton → My Books
    await spa.navigateToUserPage(page);
    await spa.waitForTransition(page);
    expect(await spaSentinelSurvived(page), 'transition fell back to a full page load').toBe(true);

    // Still on user
    expect(await spa.getStructure(page)).toBe('user');

    // Health check
    const health = await spa.healthCheck(page);
    spa.assertHealthy(health);

    // Registry health check
    await spa.assertRegistryHealthy(page, 'user');

    expect(spa.filterConsoleErrors(page.consoleErrors)).toHaveLength(0);
  });
});
