/**
 * Citation modal — full insertion flow.
 *
 * Asserts that selecting a citation result writes:
 *   - an inline (Author Year) marker in the DOM
 *   - a bibliography record in IndexedDB with the correct pointer shape
 *     (source_id for canonical-with-version / library, canonical_source_id
 *      for canonical results)
 *
 * Each test writes into a FRESH book it creates (a book the e2e user owns, in
 * edit mode). It used to insert into the shared E2E_READER_BOOK, which grew
 * another citation + bibliography row on every run.
 */

import { test, expect } from '../../fixtures/navigation.fixture.js';
import {
  findCitableParagraph,
  openCitationModal,
  lastBibliographyRecord,
  waitForCitationResults,
} from '../../helpers/citationModal.js';

test.describe('Citation modal — insertion', () => {
  test.beforeEach(async ({ page, spa }) => {
    await page.goto('/');
    await page.evaluate(() => {
      try {
        localStorage.removeItem('hyperlit:citation:scope');
        localStorage.removeItem('hyperlit:citation:shelfId');
      } catch {}
    });
    // A throwaway book of our own to cite into (lands in edit mode).
    await spa.createNewBook(page, spa);
    await page.click('h1[id="100"]');
    await page.keyboard.type('Citation insertion fixture');
    await page.keyboard.press('Enter');
    await page.keyboard.type('This paragraph exists so the citation inserter has a real node to rewrite with a marker.');
    await page.waitForTimeout(400);

    const sel = await findCitableParagraph(page, 40);
    expect(sel, 'the fresh book should carry a citable paragraph').toBeTruthy();
    await openCitationModal(page, sel, 10);
  });

  test('selecting a result inserts (Author Year) inline + writes bibliography record', async ({ page }) => {
    await page.fill('#citation-search-input', 'marx');
    const state = await waitForCitationResults(page);
    if (state !== 'results') test.skip(true, `no results for "marx" in this library (state=${state})`);

    // Snapshot existing citation-refs so we can find the new one
    const beforeIds = await page.locator('a.citation-ref').evaluateAll(els => els.map(el => el.id));

    // Click the first result
    await page.locator('.citation-result-item').first().click();

    // Wait for a new citation-ref to appear
    await page.waitForFunction(
      (before) => Array.from(document.querySelectorAll('a.citation-ref')).map(el => el.id).filter(id => !before.includes(id)).length > 0,
      beforeIds,
      { timeout: 10_000 }
    );

    const newRefId = await page.evaluate((before) => {
      const all = Array.from(document.querySelectorAll('a.citation-ref')).map(el => el.id);
      return all.find(id => !before.includes(id));
    }, beforeIds);

    expect(newRefId).toMatch(/^Ref\d+_/);

    // The inserted anchor sits inside "(Author <a>Year</a>)" — verify the year text
    const yearText = await page.locator(`a.citation-ref#${newRefId}`).textContent();
    expect(yearText).toBeTruthy();
    expect(yearText.trim().length).toBeGreaterThan(0);

    // Verify bibliography record landed in IDB
    const bib = await page.evaluate((refId) => {
      return new Promise((resolve, reject) => {
        const req = indexedDB.open('MarkdownDB');
        req.onsuccess = (e) => {
          const db = e.target.result;
          const tx = db.transaction('bibliography', 'readonly');
          const store = tx.objectStore('bibliography');
          const out = [];
          const cursorReq = store.openCursor();
          cursorReq.onsuccess = (evt) => {
            const cursor = evt.target.result;
            if (cursor) {
              if (cursor.value.referenceId === refId) out.push(cursor.value);
              cursor.continue();
            } else {
              resolve(out[0] || null);
            }
          };
          cursorReq.onerror = () => reject(new Error('cursor failed'));
        };
        req.onerror = () => reject(new Error('open MarkdownDB failed'));
      });
    }, newRefId);

    expect(bib).not.toBeNull();
    expect(bib.referenceId).toBe(newRefId);
    expect(bib.content).toBeTruthy();
    // At least one of the two pointers must be set
    expect(bib.source_id || bib.canonical_source_id).toBeTruthy();
  });

  test('canonical-only result writes canonical_source_id but null source_id', async ({ page }) => {
    // Find a result tagged source=canonical-only and click it.
    await page.fill('#citation-search-input', 'marx');
    const state = await waitForCitationResults(page);
    if (state !== 'results') test.skip(true, 'no results to pick from');

    const canonicalOnlyCount = await page.locator('.citation-result-item[data-source="canonical-only"]').count();
    if (canonicalOnlyCount === 0) {
      test.skip(true, 'no canonical-only results available — this library has the version');
    }

    const beforeIds = await page.locator('a.citation-ref').evaluateAll(els => els.map(el => el.id));

    await page.locator('.citation-result-item[data-source="canonical-only"]').first().click();

    await page.waitForFunction(
      (before) => Array.from(document.querySelectorAll('a.citation-ref')).map(el => el.id).filter(id => !before.includes(id)).length > 0,
      beforeIds,
      { timeout: 10_000 }
    );

    const newRefId = await page.evaluate((before) => {
      const all = Array.from(document.querySelectorAll('a.citation-ref')).map(el => el.id);
      return all.find(id => !before.includes(id));
    }, beforeIds);

    const bib = await page.evaluate((refId) => {
      return new Promise((resolve, reject) => {
        const req = indexedDB.open('MarkdownDB');
        req.onsuccess = (e) => {
          const db = e.target.result;
          const tx = db.transaction('bibliography', 'readonly');
          const store = tx.objectStore('bibliography');
          const out = [];
          const cursorReq = store.openCursor();
          cursorReq.onsuccess = (evt) => {
            const cursor = evt.target.result;
            if (cursor) {
              if (cursor.value.referenceId === refId) out.push(cursor.value);
              cursor.continue();
            } else {
              resolve(out[0] || null);
            }
          };
          cursorReq.onerror = () => reject(new Error('cursor failed'));
        };
        req.onerror = () => reject(new Error('open MarkdownDB failed'));
      });
    }, newRefId);

    expect(bib).not.toBeNull();
    expect(bib.canonical_source_id).toBeTruthy();
    // Canonical-only: book pointer should be empty (PR4 controller shape: book='' for canonical-only)
    expect(bib.source_id || '').toBe('');
  });
});
