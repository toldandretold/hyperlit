/**
 * Shared drag-to-resize (workbenches/shared/panelResizer.ts): every multi-pane workbench and
 * the mega-reader size their panels through it.
 *
 * Pins the splitter primitive (pointer drag, keyboard nudge, reset, the iframe pointer-events
 * guard during a drag) and the grid wrapper's persistence + suspension (the conversion page's
 * collapsed list owns its own template — an inline one must not override it).
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { makeSplitter, attachGridResizers, loadWidth, saveWidth } from '../../../resources/js/workbenches/shared/panelResizer';

const pointer = (type, x) => new PointerEvent(type, { clientX: x, button: 0, bubbles: true, pointerId: 1 });

describe('makeSplitter', () => {
  let handle;
  beforeEach(() => {
    handle = document.createElement('div');
    document.body.appendChild(handle);
  });
  afterEach(() => {
    handle.remove();
    document.body.className = '';
  });

  it('is an accessible separator', () => {
    makeSplitter(handle, { begin() {}, drag() {} });
    expect(handle.getAttribute('role')).toBe('separator');
    expect(handle.getAttribute('aria-orientation')).toBe('vertical');
    expect(handle.getAttribute('tabindex')).toBe('0');
  });

  it('reports total movement, and shields iframes only while dragging', () => {
    const drag = vi.fn();
    const end = vi.fn();
    makeSplitter(handle, { begin() {}, drag, end });
    handle.dispatchEvent(pointer('pointerdown', 100));
    expect(document.body.classList.contains('panel-resizing')).toBe(true);
    handle.dispatchEvent(pointer('pointermove', 130));
    handle.dispatchEvent(pointer('pointermove', 90));
    expect(drag.mock.calls.map((c) => c[0])).toEqual([30, -10]);
    handle.dispatchEvent(pointer('pointerup', 90));
    expect(end).toHaveBeenCalledTimes(1);
    expect(document.body.classList.contains('panel-resizing')).toBe(false);
  });

  it('nudges with the arrow keys and resets with Home / double-click', () => {
    const drag = vi.fn();
    const reset = vi.fn();
    makeSplitter(handle, { begin() {}, drag, reset });
    handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowLeft', shiftKey: true }));
    expect(drag.mock.calls.map((c) => c[0])).toEqual([20, -80]);
    handle.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home' }));
    handle.dispatchEvent(new MouseEvent('dblclick'));
    expect(reset).toHaveBeenCalledTimes(2);
  });

  it('cleanup detaches it', () => {
    const drag = vi.fn();
    const stop = makeSplitter(handle, { begin() {}, drag });
    stop();
    handle.dispatchEvent(pointer('pointerdown', 0));
    handle.dispatchEvent(pointer('pointermove', 50));
    expect(drag).not.toHaveBeenCalled();
  });
});

describe('attachGridResizers', () => {
  let grid;
  let template;
  beforeEach(() => {
    localStorage.clear();
    grid = document.createElement('div');
    document.body.appendChild(grid);
    template = '300px 500px 500px';
    // happy-dom does no layout: resolve the template the way a browser would.
    vi.spyOn(window, 'getComputedStyle').mockImplementation(() => ({
      position: 'relative',
      gridTemplateColumns: grid.style.gridTemplateColumns
        ? grid.style.gridTemplateColumns.replace('minmax(0, 1fr)', '500px')
        : template,
      columnGap: '0px',
      paddingLeft: '0px',
      getPropertyValue: () => '',
    }));
    if (!('ResizeObserver' in window)) window.ResizeObserver = class { observe() {} disconnect() {} };
  });
  afterEach(() => {
    vi.restoreAllMocks();
    grid.remove();
  });

  it('puts one handle on each column boundary', () => {
    attachGridResizers(grid, 'k');
    expect(grid.querySelectorAll('.panel-resize-handle').length).toBe(2);
  });

  it('applies persisted widths, and stands aside while suspended', () => {
    localStorage.setItem('k', JSON.stringify([250, 400]));
    let collapsed = false;
    attachGridResizers(grid, 'k', { suspended: () => collapsed });
    expect(grid.style.gridTemplateColumns).toBe('250px 400px minmax(0, 1fr)');
    collapsed = true;
    grid.classList.add('collapsed');
    return Promise.resolve().then(() => {
      expect(grid.style.gridTemplateColumns).toBe('');
    });
  });

  it('ignores persisted widths for a different column count', () => {
    localStorage.setItem('k', JSON.stringify([250]));
    attachGridResizers(grid, 'k');
    expect(grid.style.gridTemplateColumns).toBe('');
  });

  it('dragging a boundary resizes the pair and persists', () => {
    attachGridResizers(grid, 'k', { min: 100 });
    const h = grid.querySelector('.panel-resize-handle');
    h.dispatchEvent(pointer('pointerdown', 300));
    h.dispatchEvent(pointer('pointermove', 350));
    h.dispatchEvent(pointer('pointerup', 350));
    expect(grid.style.gridTemplateColumns).toBe('350px 450px minmax(0, 1fr)');
    expect(JSON.parse(localStorage.getItem('k'))).toEqual([350, 450]);
  });
});

describe('loadWidth / saveWidth', () => {
  it('round-trips one value and clears with null', () => {
    saveWidth('w', 321.6);
    expect(loadWidth('w')).toBe(322);
    saveWidth('w', null);
    expect(loadWidth('w')).toBeNull();
  });
});
