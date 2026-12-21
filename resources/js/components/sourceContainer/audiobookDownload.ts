// The "download the audiobook" button in the source container's Download row.
//
// Downloads ONE .m4b — AAC in an MP4 container with chapter markers derived
// from the book's own h1/h2 headings. That's the real audiobook format: Apple
// Books, Audiobookshelf, BookPlayer and friends read the chapter list and
// remember your place, whereas an mp3 imports into Apple Books as music with no
// chapter UI at all.
//
// The button holds its slot in the Download row from the FIRST frame (a button
// that appeared a second later used to shove its neighbours along under the
// reader's finger), so it is a state machine over a always-present button:
//   pending     — dimmed (aria-disabled) until the status read answers
//   unnarrated  — dimmed (but NOT aria-disabled — it acts); a press is the way
//                 IN to narrating the book (the panel steps aside for the audio
//                 player's own create flow)
//   unavailable — dimmed; an encrypted book or a host without ffmpeg — a press
//                 says why
//   busy        — dimmed with a % readout, while EITHER the narration run or the
//                 .m4b packaging is in flight (from the reader's point of view
//                 both are just "the audiobook isn't ready yet")
//   ready       — press to download
// Server state comes from GET /api/book-audio/{book}/audiobook, which answers
// all of that in one poll.

import { log, verbose } from '../../utilities/logger';
import { ensureCsrfToken } from '../../utilities/auth/csrf';
import { showSourcePanelToast } from '../toast/toast';

const BUTTON_ID = 'download-audiobook';
const BUSY_CLASS = 'is-busy';
/** Dimmed-but-present: pending / unnarrated / unavailable. */
const PENDING_CLASS = 'is-pending';
const UNNARRATED_LABEL = 'Not narrated yet — press to narrate this book';
const POLL_MS = 2000;
/** Stop polling a build that never reports progress rather than spinning forever. */
const MAX_POLLS = 900; // 30 minutes

interface AudiobookStatus {
  supported: boolean;
  reason?: string;
  state: 'unavailable' | 'empty' | 'buildable' | 'building' | 'ready';
  progress: number;
  message: string | null;
  sections: number;
  total_nodes: number;
  audio_nodes: number;
  stale_nodes: number;
  generating: boolean;
  bytes: number;
}

export interface AudiobookDownloadHandle {
  destroy(): void;
}

export interface AudiobookDownloadOptions {
  /** A press on the "not narrated yet" button: hand over to the narration flow. */
  onNarrate?: () => void;
}

async function fetchStatus(bookId: string): Promise<AudiobookStatus | null> {
  try {
    const resp = await fetch(`/api/book-audio/${encodeURIComponent(bookId)}/audiobook`, { credentials: 'include' });
    if (!resp.ok) return null;

    return (await resp.json()) as AudiobookStatus;
  } catch {
    return null; // offline / aborted — leave the button as it was
  }
}

function coverageNote(status: AudiobookStatus): string {
  const missing = Math.max(0, status.total_nodes - status.audio_nodes);
  const notes: string[] = [];
  if (missing > 0) notes.push(`${missing} section${missing === 1 ? '' : 's'} not narrated yet`);
  if (status.stale_nodes > 0) notes.push(`${status.stale_nodes} edited since narration`);

  return notes.length > 0 ? ` (${notes.join(', ')})` : '';
}

function describe(status: AudiobookStatus): string {
  if (status.generating) return 'Narrating this book…';
  if (status.state === 'building') return `Packaging the audiobook… ${Math.round(status.progress * 100)}%`;
  if (status.state === 'ready') {
    const mb = status.bytes / 1048576;
    return `Download audiobook — ${status.sections} sections, ${mb.toFixed(0)} MB, .m4b with chapters${coverageNote(status)}`;
  }

  return `Build and download the audiobook (.m4b with chapters)${coverageNote(status)}`;
}

export function initAudiobookDownload(
  container: HTMLElement,
  bookId: string,
  options: AudiobookDownloadOptions = {},
): AudiobookDownloadHandle | null {
  const button = container.querySelector<HTMLButtonElement>(`#${BUTTON_ID}`);
  if (!button) return null;

  const readout = button.querySelector<HTMLElement>('.audiobook-progress');
  const labelEl = button.querySelector<HTMLElement>('.audiobook-label');
  let timer: number | null = null;
  let polls = 0;
  let destroyed = false;
  let downloadWhenReady = false;
  let latest: AudiobookStatus | null = null;
  /** Why the button is dimmed-but-pressable, or null when it is live. */
  let dimmed: 'pending' | 'unnarrated' | 'unavailable' | 'unknown' | null = 'pending';

  const label = (text: string): void => {
    button.title = text;
    button.setAttribute('aria-label', text);
  };
  const setDimmed = (why: typeof dimmed, text: string): void => {
    dimmed = why;
    button.classList.add(PENDING_CLASS);
    // "Not narrated" LOOKS dimmed but is a real action (it starts narrating),
    // so it is not announced as disabled; the others only explain themselves.
    if (why === 'unnarrated') button.removeAttribute('aria-disabled');
    else button.setAttribute('aria-disabled', 'true');
    button.dataset.audiobookState = why ?? '';
    label(text);
  };
  const setLive = (): void => {
    dimmed = null;
    button.classList.remove(PENDING_CLASS);
    button.removeAttribute('aria-disabled');
    delete button.dataset.audiobookState;
  };

  const stopPolling = (): void => {
    if (timer !== null) window.clearTimeout(timer);
    timer = null;
  };

  const setBusy = (busy: boolean, percent = '', what = ''): void => {
    button.classList.toggle(BUSY_CLASS, busy);
    button.disabled = busy;
    if (readout) readout.textContent = percent;
    if (labelEl) labelEl.textContent = busy ? what : '';
  };

  const triggerDownload = (): void => {
    const a = document.createElement('a');
    a.href = `/${encodeURIComponent(bookId)}/audiobook.m4b`;
    a.download = ''; // the server's Content-Disposition supplies the real name
    document.body.appendChild(a);
    a.click();
    a.remove();
  };

  const apply = (status: AudiobookStatus | null): void => {
    if (destroyed) return;
    if (!status) {
      // Offline / refused: keep the slot, dimmed, rather than guessing. A
      // poll that fails mid-build leaves the busy state as it was.
      if (dimmed === 'pending') setDimmed('unknown', 'Couldn’t check for an audiobook');
      return;
    }
    latest = status;

    // An encrypted book or a host without ffmpeg: nothing can be packaged.
    if (!status.supported) {
      setDimmed('unavailable', 'Audiobooks aren’t available for this book');
      stopPolling();

      return;
    }
    // No narration yet: dimmed, but pressing it is the way in to narrating.
    if (status.state === 'empty' && !status.generating) {
      setDimmed('unnarrated', UNNARRATED_LABEL);
      stopPolling();

      return;
    }

    setLive();
    label(describe(status));

    if (status.state === 'ready' && downloadWhenReady) {
      downloadWhenReady = false;
      stopPolling();
      setBusy(false);
      triggerDownload();

      return;
    }
    if (status.message && downloadWhenReady) {
      downloadWhenReady = false; // the build reported a failure
      stopPolling();
      setBusy(false);

      return;
    }

    // Stay busy while we're waiting on a build we asked for, even if this one
    // reading says otherwise — a single 'buildable' between dispatch and the
    // worker starting must not cancel the download the user asked for.
    const busy = status.generating || status.state === 'building' || downloadWhenReady;
    // Name the work: a percentage alone reads like a download, and this bar is
    // the SERVER building the file — which is why a long book takes minutes.
    const packaging = status.state === 'building' || (downloadWhenReady && !status.generating);
    setBusy(
      busy,
      status.state === 'building' ? `${Math.round(status.progress * 100)}%` : '',
      status.generating ? 'narrating' : (packaging ? 'generating' : ''),
    );

    if (busy) {
      schedulePoll();

      return;
    }
    stopPolling();
  };

  function schedulePoll(): void {
    stopPolling();
    if (destroyed || polls >= MAX_POLLS) return;
    timer = window.setTimeout(() => {
      polls++;
      void fetchStatus(bookId).then(apply);
    }, POLL_MS);
  }

  const onClick = (event: Event): void => {
    event.preventDefault();
    event.stopPropagation();
    if (dimmed === 'unnarrated') {
      if (options.onNarrate) options.onNarrate();
      return;
    }
    if (dimmed === 'unavailable') {
      showSourcePanelToast(latest?.reason === 'encrypted'
        ? 'This book is encrypted, so the server can’t package an audiobook of it.'
        : 'Audiobooks can’t be packaged on this server right now.');
      return;
    }
    if (dimmed === 'pending') {
      showSourcePanelToast('Still checking whether this book has an audiobook…');
      return;
    }
    if (dimmed === 'unknown') {
      showSourcePanelToast('Couldn’t check for an audiobook — try again in a moment.');
      return;
    }
    if (!latest || button.disabled) return;

    if (latest.state === 'ready') {
      triggerDownload();

      return;
    }

    // Not packaged yet: kick off the build and download it when it lands.
    downloadWhenReady = true;
    setBusy(true, '0%', 'generating');
    void (async () => {
      try {
        const csrf = await ensureCsrfToken();
        const resp = await fetch(`/api/book-audio/${encodeURIComponent(bookId)}/audiobook`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf ?? '' },
          credentials: 'include',
        });
        if (!resp.ok) {
          const body = await resp.json().catch(() => ({}));
          downloadWhenReady = false;
          setBusy(false);
          const { alertDialog } = await import('../dialog/dialog');
          await alertDialog({
            title: 'Audiobook unavailable',
            message: (body as { message?: string }).message ?? 'The audiobook could not be prepared.',
          });

          return;
        }
        polls = 0;
        void fetchStatus(bookId).then(apply);
      } catch (e) {
        downloadWhenReady = false;
        setBusy(false);
        log.error('audiobook build request failed', '/components/sourceContainer/audiobookDownload', e);
      }
    })();
  };

  button.addEventListener('click', onClick);
  // Seat the pending state ourselves (the markup ships it too) so a rebuilt
  // button can never sit live-looking while its read is in flight.
  setDimmed('pending', 'Checking for an audiobook…');
  void fetchStatus(bookId).then(apply);
  verbose.init('audiobook download button armed', '/components/sourceContainer/audiobookDownload');

  return {
    destroy(): void {
      destroyed = true;
      stopPolling();
      button.removeEventListener('click', onClick);
    },
  };
}
