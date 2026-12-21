/**
 * The audiobook download button's state machine
 * (resources/js/components/sourceContainer/audiobookDownload.ts).
 *
 * The button holds its slot in the Download row from the FIRST frame (it used
 * to be rendered hidden and appear when the status read answered, shoving the
 * row's other buttons along under a reader's finger — see
 * tests/e2e/specs/sourceContainer). So it never hides; it is honest about the
 * situations that all look like "you can't download yet" by dimming and
 * EXPLAINING on press: still checking, no narration at all (a press is the way
 * in to narrating), a host without ffmpeg or an encrypted book, and work in
 * flight (either the narration run or the .m4b packaging). It also has to
 * survive the gap between asking for a build and the worker actually starting —
 * a single 'buildable' reading in that window used to cancel the download the
 * user asked for.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';

import { initAudiobookDownload } from '../../../resources/js/components/sourceContainer/audiobookDownload';

vi.mock('../../../resources/js/utilities/logger', () => ({
  log: { init: vi.fn(), nav: vi.fn(), content: vi.fn(), user: vi.fn(), error: vi.fn() },
  verbose: { init: vi.fn(), nav: vi.fn(), content: vi.fn(), user: vi.fn() },
  isVerboseEnabled: () => false,
}));
vi.mock('../../../resources/js/utilities/auth/csrf', () => ({
  ensureCsrfToken: vi.fn(async () => 'test-token'),
}));
const toasts = [];
vi.mock('../../../resources/js/components/toast/toast', () => ({
  showSourcePanelToast: (msg) => { toasts.push(msg); },
}));

const BOOK = 'book_1';

function status(overrides = {}) {
  return {
    supported: true,
    state: 'buildable',
    progress: 0,
    message: null,
    sections: 12,
    total_nodes: 12,
    audio_nodes: 12,
    stale_nodes: 0,
    generating: false,
    bytes: 0,
    ...overrides,
  };
}

let container;
let button;
let handle;
/** Queue of GET responses; the last one repeats. */
let statusQueue;
let postResponse;
let clicked;

function buildDom() {
  document.body.innerHTML = `
    <div id="source-container">
      <button type="button" id="download-audiobook" class="download-btn is-pending" aria-disabled="true">
        <div class="icon-wrapper">
          <svg class="download-icon"></svg>
          <span class="audiobook-progress"></span>
          <span class="audiobook-label"></span>
        </div>
      </button>
    </div>`;
  container = document.getElementById('source-container');
  button = document.getElementById('download-audiobook');
}

beforeEach(() => {
  vi.useFakeTimers();
  buildDom();
  statusQueue = [status()];
  postResponse = { ok: true, status: 202, json: async () => ({ success: true, state: 'building' }) };
  clicked = [];
  toasts.length = 0;

  globalThis.fetch = vi.fn(async (url, init) => {
    if (init?.method === 'POST') return postResponse;
    const next = statusQueue.length > 1 ? statusQueue.shift() : statusQueue[0];

    return { ok: true, json: async () => next };
  });

  // Capture the synthetic <a download> click instead of navigating.
  HTMLAnchorElement.prototype.click = function () { clicked.push(this.href); };
});

afterEach(() => {
  handle?.destroy();
  handle = null;
  vi.useRealTimers();
});

/** Drain microtasks (the initial status fetch and its chained .then). */
async function flush(rounds = 20) {
  for (let i = 0; i < rounds; i++) await Promise.resolve();
}

async function tick(ms) {
  await flush();
  await vi.advanceTimersByTimeAsync(ms);
  await flush();
}

describe('holds its slot, dimmed until it knows', () => {
  const posts = () => globalThis.fetch.mock.calls.filter(([, init]) => init?.method === 'POST');
  const press = () => button.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

  it('is present and dimmed while the status read is in flight, and says so on press', async () => {
    globalThis.fetch = vi.fn(() => new Promise(() => {})); // never answers
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.hidden).toBe(false);
    expect(button.classList.contains('is-pending')).toBe(true);
    expect(button.getAttribute('aria-disabled')).toBe('true');
    expect(button.getAttribute('aria-label')).toMatch(/checking/i);
    press();
    expect(toasts.at(-1)).toMatch(/still checking/i);
  });

  it('stays dimmed when the host cannot package audiobooks, and says why', async () => {
    statusQueue = [{ supported: false, reason: 'ffmpeg_missing', state: 'unavailable' }];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.hidden).toBe(false);
    expect(button.classList.contains('is-pending')).toBe(true);
    expect(button.getAttribute('aria-disabled')).toBe('true');
    press();
    expect(toasts.at(-1)).toMatch(/can.t be packaged/i);
    expect(posts()).toHaveLength(0);
  });

  it('stays dimmed for an encrypted book, and says it is the encryption', async () => {
    statusQueue = [{ supported: false, reason: 'encrypted', state: 'unavailable' }];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.getAttribute('aria-disabled')).toBe('true');
    press();
    expect(toasts.at(-1)).toMatch(/encrypted/i);
    expect(posts()).toHaveLength(0);
  });

  it('no narration yet: dimmed but ACTIONABLE — a press hands over to narrating', async () => {
    statusQueue = [status({ state: 'empty', sections: 0, audio_nodes: 0 })];
    const onNarrate = vi.fn();
    handle = initAudiobookDownload(container, BOOK, { onNarrate });
    await flush();

    expect(button.classList.contains('is-pending')).toBe(true);
    expect(button.hasAttribute('aria-disabled')).toBe(false); // it acts, so it isn't "disabled"
    expect(button.dataset.audiobookState).toBe('unnarrated');
    expect(button.getAttribute('aria-label')).toMatch(/narrate/i);
    press();
    expect(onNarrate).toHaveBeenCalledTimes(1);
    expect(posts()).toHaveLength(0); // narrating is the player's flow, not a package build
  });

  it('a failed status read keeps the slot dimmed rather than guessing', async () => {
    globalThis.fetch = vi.fn(async () => ({ ok: false, status: 500, json: async () => ({}) }));
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.getAttribute('aria-disabled')).toBe('true');
    press();
    expect(toasts.at(-1)).toMatch(/couldn.t check/i);
  });

  it('goes live once there is something to package', async () => {
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.hidden).toBe(false);
    expect(button.classList.contains('is-pending')).toBe(false);
    expect(button.hasAttribute('aria-disabled')).toBe(false);
    expect(button.classList.contains('is-busy')).toBe(false);
  });
});

describe('what the button says', () => {
  it('names the size and format when one is ready', async () => {
    statusQueue = [status({ state: 'ready', bytes: 29 * 1048576, sections: 169 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.title).toContain('169 sections');
    expect(button.title).toContain('29 MB');
    expect(button.title).toContain('.m4b with chapters');
  });

  it('owns up to a coverage gap instead of nagging with a dialog', async () => {
    statusQueue = [status({ total_nodes: 100, audio_nodes: 88, stale_nodes: 5 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.title).toContain('12 sections not narrated yet');
    expect(button.title).toContain('5 edited since narration');
  });

  it('says nothing about coverage when the book is fully narrated', async () => {
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.title).not.toContain('not narrated');
  });
});

describe('busy states', () => {
  it('dims while the book is still being narrated', async () => {
    statusQueue = [status({ generating: true })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.hidden).toBe(false);
    expect(button.classList.contains('is-busy')).toBe(true);
    expect(button.disabled).toBe(true);
    expect(button.title).toContain('Narrating');
  });

  it('names the work under the glyph, so a percentage cannot read as a download', async () => {
    statusQueue = [status({ state: 'building', progress: 0.36 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(container.querySelector('.audiobook-label').textContent).toBe('generating');
  });

  it('says "narrating" while the book is still being read aloud, not "generating"', async () => {
    statusQueue = [status({ generating: true })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(container.querySelector('.audiobook-label').textContent).toBe('narrating');
  });

  it('clears the label once there is nothing in flight', async () => {
    statusQueue = [status({ state: 'ready', bytes: 1048576 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(container.querySelector('.audiobook-label').textContent).toBe('');
  });

  it('shows a percentage while packaging', async () => {
    statusQueue = [status({ state: 'building', progress: 0.42 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    expect(button.classList.contains('is-busy')).toBe(true);
    expect(container.querySelector('.audiobook-progress').textContent).toBe('42%');
  });

  it('keeps polling and updating the percentage until it is ready', async () => {
    statusQueue = [
      status({ state: 'building', progress: 0.1 }),
      status({ state: 'building', progress: 0.8 }),
      status({ state: 'ready', bytes: 1048576 }),
    ];
    handle = initAudiobookDownload(container, BOOK);
    await flush();
    expect(container.querySelector('.audiobook-progress').textContent).toBe('10%');

    await tick(2100);
    expect(container.querySelector('.audiobook-progress').textContent).toBe('80%');

    await tick(2100);
    expect(button.classList.contains('is-busy')).toBe(false);
    expect(button.disabled).toBe(false);
  });
});

describe('downloading', () => {
  it('downloads immediately when one is already packaged', async () => {
    statusQueue = [status({ state: 'ready', bytes: 1048576 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    button.click();
    await flush();

    expect(globalThis.fetch).not.toHaveBeenCalledWith(expect.anything(), expect.objectContaining({ method: 'POST' }));
    expect(clicked).toHaveLength(1);
    expect(clicked[0]).toContain(`/${BOOK}/audiobook.m4b`);
  });

  it('asks for a build, waits, then downloads the result', async () => {
    statusQueue = [
      status(),                                     // initial: buildable
      status({ state: 'building', progress: 0.2 }), // the refresh right after POST
      status({ state: 'building', progress: 0.5 }), // first poll
      status({ state: 'ready', bytes: 1048576 }),   // second poll
    ];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    button.click();
    await flush();
    expect(button.classList.contains('is-busy')).toBe(true);

    await tick(2100); // building
    expect(clicked).toHaveLength(0);

    await tick(2100); // ready → auto-download
    expect(clicked).toHaveLength(1);
    expect(button.classList.contains('is-busy')).toBe(false);
  });

  it('does not give up when the first poll after dispatch still says buildable', async () => {
    // The worker has not picked the job up yet. This exact window used to
    // clear the pending download and leave the user with nothing.
    statusQueue = [
      status(),
      status(),                                  // still no sign of the build
      status({ state: 'building', progress: 0.3 }),
      status({ state: 'ready', bytes: 1048576 }),
    ];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    button.click();
    await flush();

    await tick(2100);
    expect(button.classList.contains('is-busy'), 'still waiting on the build it asked for').toBe(true);

    await tick(2100);
    await tick(2100);
    expect(clicked).toHaveLength(1);
  });

  it('stops waiting when the build reports a failure', async () => {
    statusQueue = [
      status(),
      status({ state: 'buildable', message: 'Audiobook packaging failed.' }),
    ];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    button.click();
    await flush();
    await tick(2100);

    expect(button.classList.contains('is-busy')).toBe(false);
    expect(clicked).toHaveLength(0);
  });

  it('surfaces a refusal from the server instead of spinning forever', async () => {
    postResponse = { ok: false, status: 422, json: async () => ({ message: 'This book has no narrated sections yet.' }) };
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    button.click();
    await flush(60);

    expect(button.classList.contains('is-busy')).toBe(false);
    expect(clicked).toHaveLength(0);
  });
});

describe('lifecycle', () => {
  it('stops polling on destroy, so a closed panel leaves no timer behind', async () => {
    statusQueue = [status({ state: 'building', progress: 0.2 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();
    const callsAtDestroy = globalThis.fetch.mock.calls.length;

    handle.destroy();
    handle = null;
    await tick(10_000);

    expect(globalThis.fetch.mock.calls.length).toBe(callsAtDestroy);
  });

  it('ignores clicks after destroy', async () => {
    statusQueue = [status({ state: 'ready', bytes: 1048576 })];
    handle = initAudiobookDownload(container, BOOK);
    await flush();

    handle.destroy();
    handle = null;
    button.click();
    await flush();

    expect(clicked).toHaveLength(0);
  });
});
