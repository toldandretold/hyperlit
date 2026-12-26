/**
 * The loading curtain must never outlive a failed boot.
 *
 * Every mechanism that lifts the reader's opaque resume curtain — RevealGate's
 * 4s hold cap, the ProgressOverlayEnactor's hide paths — ships INSIDE the
 * module graph. So the one failure where the curtain matters most, the module
 * graph failing to load, is the one failure none of them can answer: the page
 * sits on a black screen reading "Restoring your reading position…" with no
 * exit but Clear Site Data. Observed on prod 2026-10-08, minutes after a
 * deploy: `Importing a module script failed` out of readerEntry, curtain still
 * `data-hl-hold="1"` and opaque.
 *
 * The answer has to live in the inline <script> in layout.blade.php, because
 * that is the only code still running when no module loads. This test extracts
 * that script and RUNS it, rather than grepping for it — the point is the
 * behaviour, and a grep would pass on a release function nothing ever calls.
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const ROOT = join(import.meta.dirname, '..', '..', '..');
const layout = readFileSync(join(ROOT, 'resources', 'views', 'layout.blade.php'), 'utf8');

/** The head self-heal block — pure JS, no blade directives. */
const healScript = layout
  .split('<script>')
  .find((block) => block.includes('Deploy self-heal'))
  ?.split('</script>')[0];

function mountCurtain() {
  document.body.innerHTML = `
    <div id="initial-navigation-overlay" data-hl-hold="1"
         style="display: block; background: rgba(9, 10, 13, 0.98);"></div>`;
  return document.getElementById('initial-navigation-overlay');
}

function fireChunkError() {
  const ev = new Event('unhandledrejection');
  ev.reason = new Error('Importing a module script failed.');
  window.dispatchEvent(ev);
}

/** A failure is judged a beat after it arrives (see the leaving cases below). */
function settle() {
  vi.advanceTimersByTime(200);
}

describe('a failed boot cannot leave the curtain up', () => {
  beforeEach(() => {
    // Spies on window.location.reload persist (and accumulate calls) across
    // tests in this file otherwise — spyOn on an already-spied method returns
    // the SAME mock with its history intact.
    vi.restoreAllMocks();
    sessionStorage.clear();
    delete window.__hlReleaseCurtain;
    vi.spyOn(console, 'error').mockImplementation(() => {});
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('extracts the inline self-heal script (it must stay inline + blade-free)', () => {
    expect(healScript).toBeTruthy();
    // A blade directive here would mean the block can't be reasoned about (or
    // tested) as plain JS — and this is the code that runs when nothing else can.
    expect(healScript).not.toMatch(/\{\{|@if|@php/);
  });

  it('uncovers the page when a chunk fails and the one-shot reload is spent', () => {
    const overlay = mountCurtain();
    // A reload already happened in this tab seconds ago: healChunkError bails
    // out rather than looping — which used to mean the curtain stayed forever.
    sessionStorage.setItem('hl_chunk_reload', String(Date.now()));

    new Function(healScript)();
    fireChunkError();
    settle();

    expect(overlay.style.display).toBe('none');
    expect(overlay.dataset.hlHold).toBeUndefined();
  });

  it('re-arms after a too-soon failure and reloads when the window reopens', () => {
    // The give-up is never permanent: a failure inside the 60s spacing window
    // uncovers the page AND schedules a retry. The original one-shot version
    // quit forever here, which turned a ~30s transient (Safari failing every
    // load across a SW swap, prod 2026-11-02) into a dead tab.
    mountCurtain();
    sessionStorage.setItem('hl_chunk_reload', String(Date.now()));
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});

    new Function(healScript)();
    fireChunkError();
    settle();
    expect(reload).not.toHaveBeenCalled(); // too soon — released, not reloaded

    vi.advanceTimersByTime(70000); // spacing window reopens → retry fires
    expect(reload).toHaveBeenCalled();
  });

  it('stops retrying once the reload budget is spent — no infinite loop', () => {
    mountCurtain();
    sessionStorage.setItem('hl_chunk_reload_n', '4');
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});

    new Function(healScript)();
    fireChunkError();
    settle();

    expect(reload).not.toHaveBeenCalled();
    expect(document.getElementById('initial-navigation-overlay').style.display).toBe('none');
  });

  it('reloads when the ENTRY module graph fails to load (static import, not import())', () => {
    // A static dependency of <script type="module"> failing to fetch fires only
    // an `error` event on that script element — no window error, no rejection.
    // e2e 2026-11-29: ERR_NETWORK_CHANGED on eight modules, app never booted.
    mountCurtain();
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});
    new Function(healScript)();

    const script = document.createElement('script');
    script.type = 'module';
    document.head.appendChild(script);
    script.dispatchEvent(new Event('error')); // does not bubble — capture only
    settle();

    expect(reload).toHaveBeenCalled();
    script.remove();
  });

  it('a heal reload SAYS what failed — it is never silent', () => {
    // A silent heal surfaced in e2e as "Execution context was destroyed" with
    // no clue which module died (user-page phase 6, 2026-12-24), and left no
    // trace at all in a prod tab. The line names the failing script.
    mountCurtain();
    vi.spyOn(window.location, 'reload').mockImplementation(() => {});
    new Function(healScript)();

    const script = document.createElement('script');
    script.type = 'module';
    script.src = 'https://example.test/resources/js/pageLoad/readerEntry.ts';
    document.head.appendChild(script);
    script.dispatchEvent(new Event('error'));
    settle();

    const lines = console.error.mock.calls.map((c) => c.join(' '));
    expect(lines.some((l) => l.includes('[boot] chunk load failed — reloading to heal')
      && l.includes('readerEntry.ts'))).toBe(true);
    script.remove();
  });

  it('ignores a failed CLASSIC script or image — only the module graph is the app', () => {
    mountCurtain();
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});
    new Function(healScript)();

    const classic = document.createElement('script'); // e.g. an analytics beacon
    const img = document.createElement('img');
    document.body.append(classic, img);
    classic.dispatchEvent(new Event('error'));
    img.dispatchEvent(new Event('error'));
    settle();

    expect(reload).not.toHaveBeenCalled();
    classic.remove(); img.remove();
  });

  it('leaves a healthy curtain alone — release is for failures only', () => {
    const overlay = mountCurtain();
    new Function(healScript)();

    // An unrelated rejection must not tear the curtain down mid-restore.
    const ev = new Event('unhandledrejection');
    ev.reason = new Error('some unrelated promise blew up');
    window.dispatchEvent(ev);
    settle();

    expect(overlay.style.display).toBe('block');
    expect(overlay.dataset.hlHold).toBe('1');
  });

  it('exposes the release as a global the rest of the page can call', () => {
    new Function(healScript)();
    expect(typeof window.__hlReleaseCurtain).toBe('function');
  });

  it('arms a timer for a boot that fails with no error we recognise', () => {
    // The body script escalates the curtain at first paint; it must also arm
    // the dead-man. (Source check: that block reads body attributes and
    // storage, so running it would be testing the fixture, not the rule.)
    const escalation = layout.slice(layout.indexOf("overlay.dataset.hlHold = '1'"));
    const timer = escalation.match(/window\.__hlReleaseCurtain\([^)]*\);[\s\S]{0,80}?\}, (\d+)\)/);
    expect(timer, 'curtain escalation must arm __hlReleaseCurtain on a timer').toBeTruthy();
    // Long enough that a slow-but-healthy load never trips it (RevealGate caps
    // its hold at 4s), short enough that a dead page isn't a dead page for long.
    expect(Number(timer[1])).toBeGreaterThanOrEqual(10000);
    expect(Number(timer[1])).toBeLessThanOrEqual(30000);
  });

  it('arms the dead-man at FIRST PAINT only — never when an SPA nav re-runs the script', () => {
    // A template-switching SPA nav re-executes the body's inline scripts
    // (contentSwapHelpers.replaceBodyContent). Ungated, that re-armed the timer
    // mid-session with "Loading… N%" as its untouched-text baseline, and the
    // fixed per-stage percentages made a later nav look untouched 20s on — a
    // healthy curtain torn down (cross-book-navigation-stress, 2026-11-29).
    const escalation = layout.slice(layout.indexOf("overlay.dataset.hlHold = '1'"));
    const armSite = escalation.slice(0, escalation.indexOf('boot never finished'));
    // The guard must sit directly on the IIFE that owns the dead-man's timer.
    expect(armSite).toMatch(
      /if \(document\.readyState === 'loading'\) \(function \(\) \{(?:(?!\}\)\(\);)[\s\S])*setTimeout\(function \(\) \{(?:(?!\}\)\(\);)[\s\S])*$/,
    );
  });

  // Kept LAST: these dispatch beforeunload/pagehide on the shared window, which marks every
  // script instance earlier tests installed as leaving too.
  it('a page being navigated away does not heal: no reload, no budget spent, curtain untouched', () => {
    // Safari rejects a leaving document's in-flight imports with the broken-deploy message.
    // In a framed reader (/maintainer/hypercites panes) a reload here raced the host's new src
    // and burned the reload budget every frame shares through sessionStorage.
    const overlay = mountCurtain();
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});
    new Function(healScript)();

    fireChunkError();                              // the abort's rejection can arrive first…
    window.dispatchEvent(new Event('beforeunload')); // …with the unload a moment behind it
    settle();

    expect(reload).not.toHaveBeenCalled();
    expect(sessionStorage.getItem('hl_chunk_reload_n')).toBeNull();
    expect(overlay.style.display).toBe('block');
  });

  it('a chunk failure long after a cancelled leave heals normally again', () => {
    // beforeunload can be cancelled (the page stays) — the leaving mark expires.
    mountCurtain();
    const reload = vi.spyOn(window.location, 'reload').mockImplementation(() => {});
    new Function(healScript)();
    window.dispatchEvent(new Event('beforeunload'));

    vi.advanceTimersByTime(6000);
    fireChunkError();
    settle();

    expect(reload).toHaveBeenCalled();
  });
});
