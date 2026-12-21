// The "download the original PDF" button in the source container's Download
// row ("PDF phile"). A book imported from a PDF keeps its upload at
// resources/markdown/{book}/original.pdf — this button hands the reader that
// file, OCR warts and all. PDF only, deliberately: an original epub/docx
// would read as a confusing duplicate of our epub/docx EXPORTS (those
// originals stay in the owner's download-all zip).
//
// The button holds its slot from the FIRST frame, dimmed (aria-disabled),
// and ONE HEAD probe against the download route itself decides it —
// /{book}/original.pdf answers existence AND access in a single bodyless
// request (Laravel serves HEAD for GET routes automatically), so there is no
// separate status endpoint. It used to be rendered hidden and appear when the
// probe answered, which pushed the row's next button along under the reader's
// finger. Now: 200 → live; 404 → stays dimmed and a press explains there is
// no PDF; 403 / offline → stays dimmed and says it isn't available.
import { drainResponse } from '../../utilities/drainResponse';
import { verbose } from '../../utilities/logger';
import { showSourcePanelToast } from '../toast/toast';
import { isSyntheticBook } from './helpers';

const BUTTON_ID = 'download-original-pdf';
const PENDING_CLASS = 'is-pending';

export const NO_PDF_MESSAGE = 'Hey pdf-phile, this book was not created from a PDF, so we don’t have one.';

export interface OriginalPdfDownloadHandle {
  destroy(): void;
}

type PdfState = 'pending' | 'present' | 'absent' | 'unavailable';

export function initOriginalPdfDownload(
  container: HTMLElement,
  bookId: string,
): OriginalPdfDownloadHandle | null {
  const button = container.querySelector<HTMLButtonElement>(`#${BUTTON_ID}`);
  if (!button) return null;

  // Synthetic shelf books and sub-books (footnotes/hyperlights) have no
  // original.pdf by construction (buildSourceHtml doesn't render the button
  // for them); never probe.
  if (isSyntheticBook(bookId) || bookId.includes('/')) return null;

  let destroyed = false;
  let state: PdfState = 'pending';
  const url = `/${encodeURIComponent(bookId)}/original.pdf`;

  const setState = (next: PdfState): void => {
    state = next;
    button.dataset.pdfState = next;
    const live = next === 'present';
    button.classList.toggle(PENDING_CLASS, !live);
    if (live) button.removeAttribute('aria-disabled');
    else button.setAttribute('aria-disabled', 'true');
    const label = {
      pending: 'Checking for the original PDF…',
      present: 'Download the original PDF this book was imported from',
      absent: 'No original PDF — this book wasn’t made from one',
      unavailable: 'The original PDF isn’t available to you',
    }[next];
    button.title = label;
    button.setAttribute('aria-label', label);
  };

  const onClick = (event: Event): void => {
    event.preventDefault();
    event.stopPropagation();
    if (state === 'absent') { showSourcePanelToast(NO_PDF_MESSAGE); return; }
    if (state === 'unavailable') { showSourcePanelToast('The original PDF isn’t available to you.'); return; }
    if (state === 'pending') { showSourcePanelToast('Still checking whether this book has its original PDF…'); return; }
    const a = document.createElement('a');
    a.href = url;
    a.download = ''; // the server's Content-Disposition supplies the real name
    document.body.appendChild(a);
    a.click();
    a.remove();
  };

  button.addEventListener('click', onClick);
  setState('pending');

  void (async () => {
    try {
      const resp = await drainResponse(
        await fetch(url, { method: 'HEAD', credentials: 'include' }),
      );
      if (destroyed) return;
      if (resp.ok) {
        setState('present');
        verbose.init('original-pdf download button enabled', '/components/sourceContainer/originalPdfDownload');
      } else {
        setState(resp.status === 404 ? 'absent' : 'unavailable');
      }
    } catch {
      if (!destroyed) setState('unavailable'); // offline / aborted
    }
  })();

  return {
    destroy(): void {
      destroyed = true;
      button.removeEventListener('click', onClick);
    },
  };
}
