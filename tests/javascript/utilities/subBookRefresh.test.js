/**
 * utilities/subBookRefresh.ts — "is this sub-book being refreshed from the server?".
 * A highlight saved into a sub-book while its refresh was in flight was wiped by the refresh's
 * rewrite (mega-reader e2e: a second highlight in a footnote that already had one came up empty).
 */
import { describe, it, expect, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { trackSubBookRefresh, isSubBookRefreshing, whenSubBookRefreshed } from '../../../resources/js/utilities/subBookRefresh';

describe('subBookRefresh', () => {
  it('is in flight until the refresh settles, then retires itself', async () => {
    let done;
    trackSubBookRefresh('b/Fn1', new Promise((r) => { done = r; }));
    expect(isSubBookRefreshing('b/Fn1')).toBe(true);
    const waited = whenSubBookRefreshed('b/Fn1');
    done();
    await waited;
    await Promise.resolve();
    expect(isSubBookRefreshing('b/Fn1')).toBe(false);
  });

  it('a failed refresh still settles (never rejects)', async () => {
    trackSubBookRefresh('b/Fn2', Promise.reject(new Error('offline')));
    await expect(whenSubBookRefreshed('b/Fn2')).resolves.toBeUndefined();
    await Promise.resolve();
    expect(isSubBookRefreshing('b/Fn2')).toBe(false);
  });

  it('a refresh that never lands releases the writer after the cap', async () => {
    vi.useFakeTimers();
    trackSubBookRefresh('b/Fn3', new Promise(() => {}));
    const waited = whenSubBookRefreshed('b/Fn3', 1000);
    await vi.advanceTimersByTimeAsync(1000);
    await expect(waited).resolves.toBeUndefined();
    vi.useRealTimers();
  });

  it('enrichment is tracked and the highlight creator waits for it (source check)', () => {
    const loader = readFileSync(resolve(__dirname, '../../../resources/js/hyperlitContainer/subBookLoader.ts'), 'utf8');
    expect(loader.match(/trackSubBookRefresh\(subBookId, enrichSubBookFromDB\(/g)).toHaveLength(2);
    expect(loader.match(/^\s*enrichSubBookFromDB\(/gm)).toBeNull();
    const create = readFileSync(resolve(__dirname, '../../../resources/js/hyperlights/createHighlight.ts'), 'utf8');
    const body = create.slice(create.indexOf('export async function createHighlightHandler'));
    expect(body.indexOf('whenSubBookRefreshed(bookId)')).toBeGreaterThan(0);
    expect(body.indexOf('whenSubBookRefreshed(bookId)')).toBeLessThan(body.indexOf('selection.getRangeAt(0)'));
  });
});
