/**
 * Make a host page wear its framed reader's theme.
 *
 * The workbenches and the mega-reader frame the REAL reader, which resolves its theme from the
 * user's settings (settings cog → theme / vibe; synced to the account), not from whatever this
 * host page guessed from localStorage before paint. So the frame is the source of truth: copy
 * its `theme-*` body class AND its resolved colour tokens onto the host, and keep following as
 * the reader's own theme changes (the cog inside the frame, a vibe applying late).
 *
 * Copying the computed tokens — not just the class — is what makes a VIBE (custom CSS the
 * host doesn't load) carry over too.
 */

const THEME_CLASS = /^theme-/;

/** Tokens the workbench / mega-reader CSS is written against. */
const TOKENS = [
  '--color-background',
  '--color-text',
  '--color-primary',
  '--color-secondary',
  '--color-accent',
  '--color-link',
  '--color-link-hover',
  '--color-strong',
  '--color-label',
  '--color-text-secondary',
  '--color-text-faint',
  '--border-subtle',
  '--border-faint',
  '--border-button',
  '--hyperlit-orange',
  '--hyperlit-pink',
  '--hyperlit-aqua',
  '--hyperlit-black',
  '--hyperlit-white',
  '--container-glass-bg',
  '--container-solid-bg',
  '--font-family-base',
];

function copyTheme(frame: HTMLIFrameElement, host: HTMLElement): boolean {
  let body: HTMLElement | null = null;
  try {
    body = frame.contentDocument?.body ?? null;
  } catch {
    return false;
  }
  if (!body) return false;

  const theirs = Array.from(body.classList).filter((c) => THEME_CLASS.test(c));
  if (!theirs.length) return false;
  Array.from(host.classList).filter((c) => THEME_CLASS.test(c)).forEach((c) => host.classList.remove(c));
  theirs.forEach((c) => host.classList.add(c));

  const cs = frame.contentWindow!.getComputedStyle(body);
  for (const token of TOKENS) {
    const v = cs.getPropertyValue(token).trim();
    if (v) host.style.setProperty(token, v);
    else host.style.removeProperty(token);
  }
  return true;
}

/**
 * Follow `frame`'s theme for as long as it lives. Re-attaches on every load of the frame (a new
 * document = a new body to watch). Returns a stop function.
 */
export function followFrameTheme(frame: HTMLIFrameElement, host: HTMLElement = document.body): () => void {
  let observer: MutationObserver | null = null;
  let poll = 0;

  const watch = (): void => {
    observer?.disconnect();
    observer = null;
    window.clearInterval(poll);
    let body: HTMLElement | null = null;
    try {
      body = frame.contentDocument?.body ?? null;
    } catch {
      return;
    }
    if (!body) return;
    copyTheme(frame, host);
    // The reader applies its theme (and a vibe's <style>) after boot — watch the body class and
    // the head for late stylesheets.
    observer = new MutationObserver(() => copyTheme(frame, host));
    observer.observe(body, { attributes: true, attributeFilter: ['class', 'style'] });
    const head = frame.contentDocument?.head;
    if (head) observer.observe(head, { childList: true });
    // Belt and braces for the first seconds of boot (theme resolved from the server preference).
    let tries = 0;
    poll = window.setInterval(() => {
      copyTheme(frame, host);
      if (++tries >= 10) window.clearInterval(poll);
    }, 500);
  };

  frame.addEventListener('load', watch);
  watch();

  return () => {
    frame.removeEventListener('load', watch);
    observer?.disconnect();
    window.clearInterval(poll);
  };
}
