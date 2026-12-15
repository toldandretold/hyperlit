/**
 * Host pages wear their framed reader's theme (workbenches/shared/frameTheme.ts): the reader
 * resolves its theme from the user's settings, so the frame — not the host's localStorage
 * guess — is the source of truth, and a later change inside the frame (the settings cog)
 * follows through.
 */
import { describe, it, expect, afterEach } from 'vitest';
import { followFrameTheme } from '../../../resources/js/workbenches/shared/frameTheme';

describe('followFrameTheme', () => {
  let frame;
  afterEach(() => {
    frame?.remove();
    document.body.className = '';
    document.body.removeAttribute('style');
  });

  it('copies the frame body theme class onto the host and follows changes', async () => {
    document.body.classList.add('theme-sepia', 'mega-host');
    frame = document.createElement('iframe');
    document.body.appendChild(frame);
    const inner = frame.contentDocument;
    inner.body.className = 'theme-dark other';
    inner.body.style.setProperty('--color-background', '#111111');

    const stop = followFrameTheme(frame);
    expect(document.body.classList.contains('theme-dark')).toBe(true);
    expect(document.body.classList.contains('theme-sepia')).toBe(false);
    expect(document.body.classList.contains('mega-host')).toBe(true);
    expect(document.body.style.getPropertyValue('--color-background')).toBe('#111111');

    inner.body.className = 'theme-light';
    await new Promise((r) => setTimeout(r, 0));
    expect(document.body.classList.contains('theme-light')).toBe(true);
    expect(document.body.classList.contains('theme-dark')).toBe(false);
    stop();
  });
});
