/**
 * The settings panel's MEGA button: into the wide reader (/mega/{book}) at the reader's current
 * place, and — inside it — back out to the ordinary reader for the same book and place.
 *
 * Shown on reader pages on desktops and tablets only (a phone gets the ordinary reader: see
 * isPhoneScreen). Inside /mega each column is a framed reader, so leaving navigates the TOP page.
 */
import { isMegaEmbed } from '../utilities/embeddedReader';
import { getFreshAnchor } from '../scrolling/readingAnchor';
import { isPhoneScreen } from './protocol';

/** The book's URL segment as the reader shows it (its slug when it has one). */
function bookSegment(): string | null {
  const seg = window.location.pathname.split('/').filter(Boolean)[0];
  return seg ? decodeURIComponent(seg) : null;
}

function placeHash(): string {
  const bookId = document.querySelector('.main-content')?.id || '';
  const anchor = bookId ? getFreshAnchor(bookId) : null;
  return anchor?.elementId ? `#${encodeURIComponent(anchor.elementId)}` : '';
}

export function megaButtonState(): { shown: boolean; active: boolean } {
  const onReader = document.body.dataset.page === 'reader' && !!document.querySelector('.main-content');
  return { shown: onReader && !isPhoneScreen(window.screen), active: isMegaEmbed() };
}

export function toggleMegaReader(): void {
  const seg = bookSegment();
  if (!seg) return;
  const hash = placeHash();
  if (isMegaEmbed()) {
    // Out of the wide reader: the TOP page goes to this column's book, at its place.
    (window.top || window).location.assign(`/${encodeURIComponent(seg)}${hash}`);
  } else {
    window.location.assign(`/mega/${encodeURIComponent(seg)}${hash}`);
  }
}
