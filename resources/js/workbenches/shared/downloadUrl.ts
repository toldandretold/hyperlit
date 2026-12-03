/**
 * Hand an attachment URL (a case file, a bundle, an export) to the browser as a DOWNLOAD,
 * never as a navigation of this page.
 *
 * The consoles used `window.location.href = url` and relied on the `Content-Disposition:
 * attachment` response to keep the page where it was. That holds in Chromium, but WebKit
 * treats the assignment as a navigation of THIS document from the moment it starts, and
 * cancels the page's in-flight fetches — on /maintainer/hypercites, ✕ reject downloads the case
 * and then refetches the list, so in Safari every reject left a stale list reading "failed to
 * load" until a full refresh (caught by tests/e2e/specs/maintainer/hypercite-review-soak.spec.js
 * under the webkit config). Any poll running at that moment died the same way.
 *
 * An anchor with a `download` attribute is a download by definition, so no navigation starts.
 * The attribute is left EMPTY so the server's Content-Disposition filename wins, and it also
 * keeps the reader's SPA link handler away (it skips `[download]` links — see
 * tests/javascript/SPA/navigation/downloadLinksBypassSpa.test.js).
 */
export function downloadUrl(url: string): void {
  const a = document.createElement('a');
  a.href = url;
  a.download = '';
  a.rel = 'noopener';
  a.hidden = true;
  document.body.appendChild(a);
  a.click();
  a.remove();
}
