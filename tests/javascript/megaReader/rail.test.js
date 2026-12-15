/**
 * Mega-reader connections rail (megaReader/rail.ts) — the in-frame side of /mega/{book}.
 *
 * Behaviour pinned here:
 *  - outside a mega frame the rail does nothing and claims no clicks (the normal reader is
 *    untouched);
 *  - in a mega frame it mounts beside the text, and a ↗ citing link / a single-citer
 *    underline asks the HOST for a new column (`mega:open`) instead of opening the container;
 *  - it never writes to the book's content DOM (a read-mode heal re-persists DOM HTML, so a
 *    stray rail attribute could leak into stored content);
 *  - the click choke point (`handleUnifiedContentClick`) routes to the rail BEFORE it writes
 *    history or builds container content (source check — the container module's import
 *    chain doesn't load under happy-dom).
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const setFrameElement = (value) => {
  Object.defineProperty(window, 'frameElement', { configurable: true, get: () => value });
};

function mountReader() {
  document.body.innerHTML = `
    <div class="reader-content-wrapper">
      <main id="bookA" class="main-content">
        <p id="100" data-node-id="n1">Text <a id="cite1" href="/bookB#hypercite_z">↗</a>
          and <sup fn-count-id="1" id="Fn1_x">1</sup></p>
      </main>
    </div>`;
  return document.querySelector('.main-content');
}

describe('mega rail', () => {
  let rail;
  let post;

  beforeEach(async () => {
    vi.resetModules();
    if (!('IntersectionObserver' in window)) {
      window.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
    }
    post = vi.spyOn(window.parent, 'postMessage').mockImplementation(() => {});
    rail = await import('../../../resources/js/megaReader/rail');
  });

  afterEach(async () => {
    // A card's expand / post-open loads container modules in the background; let those settle
    // before the environment is torn down, or they land on a dead window (unhandled rejections).
    await vi.dynamicImportSettled();
    rail.destroyMegaRail();
    setFrameElement(null);
    vi.restoreAllMocks();
    document.body.innerHTML = '';
  });

  it('is inert outside a mega frame', async () => {
    setFrameElement(null);
    mountReader();
    rail.initMegaRail();
    expect(document.getElementById('mega-rail')).toBeNull();
    expect(await rail.focusMegaRail([{ type: 'footnote' }], document.querySelector('sup'))).toBe(false);
  });

  it('mounts beside the text and announces itself to the host', () => {
    const frame = document.createElement('iframe');
    frame.setAttribute('data-mega-frame', '');
    setFrameElement(frame);
    mountReader();
    rail.initMegaRail();
    expect(document.getElementById('mega-rail')).not.toBeNull();
    expect(document.body.classList.contains('mega-embed')).toBe(true);
    expect(post).toHaveBeenCalledWith({ type: 'mega:ready', book: 'bookA' }, window.location.origin);
    // One chip per kind.
    expect(document.querySelectorAll('.mega-rail-chip').length).toBe(4);
  });

  it('a ↗ in the TEXT opens its card first and only ASKS the host to connect — never to open', async () => {
    const frame = document.createElement('iframe');
    frame.setAttribute('data-mega-frame', '');
    setFrameElement(frame);
    const main = mountReader();
    const before = main.innerHTML;
    rail.initMegaRail();
    const link = document.getElementById('cite1');
    const ct = [{ type: 'hypercite-citation', targetBook: 'bookB', targetHyperciteId: 'hypercite_z' }];
    const handled = await rail.focusMegaRail(ct, link);
    expect(handled).toBe(true);
    expect(document.querySelector('.mega-card.is-pinned'), 'the card is the answer').not.toBeNull();
    // Connect-only: the host lights the band if bookB is open and otherwise ignores it — the
    // frame never decides from its own (possibly stale) idea of what is open.
    const opens = post.mock.calls.map((c) => c[0]).filter((m) => m.type === 'mega:open');
    expect(opens).toHaveLength(1);
    expect(opens[0]).toMatchObject({ type: 'mega:open', book: 'bookB', target: 'hypercite_z', connectOnly: true });
    expect(opens[0].fromSelector).toContain('hypercite_z');
    expect(main.innerHTML).toBe(before);
  });

  it('host messages collapse and restore the rail', () => {
    const frame = document.createElement('iframe');
    frame.setAttribute('data-mega-frame', '');
    setFrameElement(frame);
    mountReader();
    rail.initMegaRail();
    window.dispatchEvent(new MessageEvent('message', { data: { type: 'mega:rail', collapsed: true }, origin: window.location.origin }));
    expect(document.body.classList.contains('mega-rail-collapsed')).toBe(true);
    window.dispatchEvent(new MessageEvent('message', { data: { type: 'mega:rail', collapsed: false }, origin: window.location.origin }));
    expect(document.body.classList.contains('mega-rail-collapsed')).toBe(false);
    // Foreign origins are ignored.
    window.dispatchEvent(new MessageEvent('message', { data: { type: 'mega:rail', collapsed: true }, origin: 'https://evil.example' }));
    expect(document.body.classList.contains('mega-rail-collapsed')).toBe(false);
  });

  it('destroy removes everything it added', () => {
    const frame = document.createElement('iframe');
    frame.setAttribute('data-mega-frame', '');
    setFrameElement(frame);
    mountReader();
    rail.initMegaRail();
    rail.destroyMegaRail();
    expect(document.getElementById('mega-rail')).toBeNull();
    expect(document.getElementById('mega-rail-bands')).toBeNull();
    expect(document.body.classList.contains('mega-embed')).toBe(false);
  });
});

describe('handleUnifiedContentClick routes to the rail first (source check)', () => {
  const src = readFileSync(resolve(__dirname, '../../../resources/js/hyperlitContainer/index.ts'), 'utf8');
  const start = src.indexOf('export async function handleUnifiedContentClick');
  const body = src.slice(start);

  it('checks isMegaEmbed and routes to the rail before any history write or content build', () => {
    const mega = body.indexOf('isMegaEmbed()');
    expect(mega).toBeGreaterThan(0);
    expect(mega).toBeLessThan(body.indexOf('history.replaceState'));
    expect(mega).toBeLessThan(body.indexOf('buildUnifiedContent('));
    expect(body.slice(mega, mega + 600)).toContain('routeMegaClick(contentTypes, element, { newHighlightIds, isNewFootnote })');
  });

  it('only AI-brain answers bypass the rail (new highlights / footnotes are edited in their card)', () => {
    const guard = body.slice(body.indexOf('MEGA-READER'), body.indexOf('isMegaEmbed()'));
    expect(guard).toContain('!options.brainModeHighlightId');
    expect(guard).not.toContain('megaOpenContainer');
  });
});
