// "Listen to this book" — per-node TTS player. ButtonRegistry component
// (pages: ['reader']): initAudioPlayer runs on every reader entry (full load
// AND in-SPA book open), destroyAudioPlayer on exit, so it survives SPA nav.
//
// Entry point is the Listen button INSIDE the settings menu (settings-panel
// blade → settingsContainer delegation → openAudioPlayer()). Nothing is on
// screen until then: audio exists → the mini player pill appears at the
// bottom and playback starts from the reader's position; no audio → cost-
// confirm dialog → requester-pays generation with progress (and cancel) in
// the same pill. Sub-books hide the Listen button. Encrypted books show it:
// audio from before the lock plays via client-side decryption
// (encryptedAudio.ts); creating NEW audio is impossible (explained on press).

import { log, verbose } from '../../utilities/logger';
import { ensureCsrfToken } from '../../utilities/auth/csrf';
import { drainResponse } from '../../utilities/drainResponse';
import { currentLazyLoader } from '../../pageLoad/currentLazyLoaderState';
import { isBookEncrypted } from '../../e2ee/registry';
import { isNativeShell } from '../../utilities/nativeBridge';
import { isByoTtsActive } from '../../aiProviders/profiles';
import { startLocalGeneration, type LocalGenerationHandle } from '../../aiProviders/tts/localGeneration';
import { loadLocalAudio, toPlayerManifest, localResolveSrc, countLocalIncomplete } from './localSource';
import { alertDialog, confirmDialog } from '../dialog/dialog';
import { fetchAudioManifest, staleCount, type AudioManifest } from './manifest';
import { confirmAndGenerate, formatPrice, pollGenerationProgress, refreshStatus, requestGeneration, stopProgressPolling } from './generation';
import { PlaybackController, type PlaylistEntry } from './playbackController';
import { PlayerBar } from './playerBar';
import { installAudioTraceGlobal } from './audioTrace';
import { initPlayerDrag, type PlayerDragHandle } from './playerDrag';

let controller: PlaybackController | null = null;
let bar: PlayerBar | null = null;
let drag: PlayerDragHandle | null = null;
let manifest: AudioManifest | null = null;
let busy = false;
let generating = false;
let active = false; // component initialized on a reader page
let usingLocalAudio = false; // playing MP3s from the native shell's disk store
let localGen: LocalGenerationHandle | null = null; // in-flight local BYO narration

function bookId(): string | null {
  return currentLazyLoader?.bookId ?? null;
}

export interface OpenAudioPlayerOptions {
  /** Fires once the player actually TAKES OVER — playback starts, or the user
   *  accepted a narration run (or one is already in flight). Never on a
   *  decline. The source panel's dimmed audiobook button uses it to close
   *  itself only then: a mis-press answered "Cancel" leaves the reader where
   *  they were. */
  onProceed?: () => void;
}

/** Settings-menu entry point (delegated in settingsContainer/index.ts), and the
 *  source panel's "not narrated yet" audiobook button. */
export function openAudioPlayer(options: OpenAudioPlayerOptions = {}): void {
  void handlePlayPress(options.onProceed);
}

/** Encrypted book with NO audio yet: the server never sees plaintext, so it
 *  can't CREATE a narration — EXPLAIN that instead of silently doing nothing
 *  (the silent guard used to eat the press when the E2EE flag loaded after
 *  button sync). Books that had audio before locking keep it (encrypted in
 *  place) and play fine — this dialog is only for the creation gap. */
async function showEncryptedNotice(): Promise<void> {
  await alertDialog({
    title: 'Audio creation unavailable for encrypted books',
    // NOTE: alertDialog escapes its message (XSS posture) — HTML tags would
    // render as literal text. pre-line honours \n, so the list is plain text.
    message: 'Creating an audiobook is unavailable while a book is encrypted. The server never sees the text, so it can\'t narrate it. That will become possible with "hyperlit.local". Email sam@hyperlit.io and pester him to make it!\n\n'
      + 'What you *can* do:\n'
      + '1. Make the book private (unencrypted).\n'
      + '2. Create the audiobook.\n'
      + '3. Re-encrypt the book — the audio files are encrypted along with it, and you can keep listening.\n\n'
      + 'One caveat: during creation, the unencrypted text is sent to the text-to-speech model via an external API.',
  });
}

/** Decrypting audio needs the book DEK — prompt the passkey unlock if the
 *  vault is locked (rare here: opening an encrypted book already unlocks it). */
async function ensureVaultUnlocked(): Promise<void> {
  const { isVaultUnlocked } = await import('../../e2ee/keys');
  if (await isVaultUnlocked()) return;
  const { showUnlockModal } = await import('../../e2ee/ui/unlockModal');
  await showUnlockModal(); // throws if dismissed
}

async function handlePlayPress(onProceed?: () => void): Promise<void> {
  let proceeded = false;
  const proceed = (): void => {
    if (proceeded) return;
    proceeded = true;
    onProceed?.();
  };
  const id = bookId();
  if (!id || busy || id.includes('/')) return;

  // Toggle when already active (encrypted playback toggles the same way).
  if (controller && controller.getState() === 'playing') {
    controller.pause();

    return;
  }
  if (controller && controller.getState() === 'paused') {
    void controller.resume();

    return;
  }

  // Native shell: LOCALLY generated audio (BYO voice provider, MP3s on this
  // Mac) takes precedence over server audio. Staleness is computed locally by
  // re-hashing the current speakable text.
  if (isNativeShell() && !isBookEncrypted(id)) {
    busy = true;
    try {
      const local = await loadLocalAudio(id);
      if (local) {
        manifest = await toPlayerManifest(id, local);
        const stale = staleCount(manifest);
        const incomplete = await countLocalIncomplete(id, local);
        const updating = await offerLocalContinueOrUpdate(id, stale, incomplete);
        proceed(); // either answer plays or narrates
        if (updating) {
          return; // update/continue accepted — local generation replays when done
        }
        usingLocalAudio = true;
        await startPlayback(id);

        return;
      }
    } finally {
      busy = false;
    }
  }

  // Encrypted book: audio that existed at lock time was encrypted in place
  // (e2ee/audioBlobs.ts) and plays via client-side decryption. What CAN'T
  // happen is creating/updating audio (the server would need plaintext).
  if (isBookEncrypted(id)) {
    busy = true;
    try {
      manifest = await fetchAudioManifest(id);
      if (!manifest || Object.keys(manifest.nodes).length === 0) {
        void showEncryptedNotice();

        return;
      }
      await ensureVaultUnlocked();
      proceed();
      await startPlayback(id);
    } catch (e) {
      // Unlock dismissed / decrypt failed — playback just doesn't start.
      verbose.content(`audioPlayer: encrypted playback not started: ${e}`, '/components/audioPlayer');
    } finally {
      busy = false;
    }

    return;
  }

  busy = true;
  try {
    manifest = await fetchAudioManifest(id);
    const hasAudio = manifest && Object.keys(manifest.nodes).length > 0;

    if (!hasAudio) {
      // BYO voice provider active (native shell): narrate on THIS Mac with the
      // user's own key — free, stored locally, no server involvement.
      if (isNativeShell() && await isByoTtsActive()) {
        const accepted = await confirmDialog({
          title: 'Generate audiobook on this Mac',
          message: 'This book will be narrated using your own voice provider (app settings, ⌘,). '
            + 'The audio is stored only on this Mac — no credits are charged.\n\n'
            + 'To use server generation instead, deactivate your voice provider first.',
          confirmLabel: 'Generate locally',
          cancelLabel: 'Cancel',
        });
        if (accepted) { proceed(); runLocalGeneration(id); }

        return;
      }

      const status = await refreshStatus(id);
      if (!status) return;
      // Someone else's run may already be in flight — just watch it.
      if (!status.generating) {
        const accepted = await confirmAndGenerate(id, status);
        if (!accepted) return;
      }
      proceed();
      generating = true;
      bar?.show();
      bar?.setGenerating(true);
      bar?.setStatus('Generating audio…');
      watchGeneration(id, /*playWhenDone*/ true);

      return;
    }

    // Audio exists: offer to continue/update if narration is incomplete or
    // stale. Decided HERE, at the press — the pill stays clean during playback.
    const updating = !!manifest && await offerContinueOrUpdate(id);
    proceed(); // either answer plays or narrates
    if (updating) {
      return; // accepted — watchGeneration takes over and auto-plays
    }

    await startPlayback(id);
  } finally {
    busy = false;
  }
}

/**
 * "Narration is incomplete and/or out of date — continue (price) | listen
 * anyway". Returns true when a run was accepted (caller stops; the watcher
 * plays when ready). Any decline/failure falls back to listening to the
 * current audio.
 *
 * The server job is idempotent (hash-skip), so "continue" and "update" are the
 * SAME POST /generate call — only the dialog wording differs. A cancelled run
 * left nodes un-narrated; this detects that gap via audio_nodes < total_nodes
 * and offers to finish the job rather than silently playing a partial book.
 */
async function offerContinueOrUpdate(id: string): Promise<boolean> {
  const status = await refreshStatus(id);
  if (!status) return false;

  const missing = status.total_nodes - status.audio_nodes;
  const stale = status.stale_nodes;
  if (missing <= 0 && stale <= 0) return false;

  const billableChars = status.missing_chars + status.stale_chars;
  const price = formatPrice(status);

  let title: string;
  let message: string;
  let confirmLabel: string;

  if (missing > 0 && stale > 0) {
    title = 'Continue audiobook?';
    message = `${missing} section(s) haven't been narrated yet and ${stale} have been edited (${billableChars.toLocaleString()} characters, ${price}). Continue narration? Everyone who reads this book gets the update.`;
    confirmLabel = `Continue (${price})`;
  } else if (missing > 0) {
    title = 'Continue audiobook?';
    message = `${missing} section(s) haven't been narrated yet (${billableChars.toLocaleString()} characters, ${price}). Continue narration? Everyone who reads this book can listen for free.`;
    confirmLabel = `Continue (${price})`;
  } else {
    title = 'Audio is out of date';
    message = `${stale} section(s) have been edited since this audiobook was narrated (${billableChars.toLocaleString()} characters, ${price}). Update now or listen to the current audio.`;
    confirmLabel = `Update (${price})`;
  }

  const wantsUpdate = await confirmDialog({
    title,
    message,
    confirmLabel,
    cancelLabel: 'Listen anyway',
  });
  if (!wantsUpdate) return false;

  const accepted = status.generating || await requestGeneration(id);
  if (!accepted) return false; // 401/402/etc alerts shown — fall back to old audio

  generating = true;
  bar?.show();
  bar?.setGenerating(true);
  bar?.setStatus(missing > 0 ? 'Generating audio…' : 'Updating audio…');
  watchGeneration(id, /*playWhenDone*/ true);

  return true;
}

/**
 * Local flavour: incomplete narration and/or edits since the last LOCAL
 * narration — re-narrate with the user's own provider (free). Hash-skip means
 * only the missing/changed nodes are synthesized. Declining just plays the
 * current audio.
 */
async function offerLocalContinueOrUpdate(
  id: string,
  stale: number,
  incomplete: number,
): Promise<boolean> {
  if (stale === 0 && incomplete === 0) return false;
  if (!(await isByoTtsActive())) return false; // no provider — play what exists

  let title: string;
  let message: string;

  if (incomplete > 0 && stale > 0) {
    title = 'Continue audiobook?';
    message = `${incomplete} section(s) haven't been narrated yet and ${stale} have been edited. Continue with your own voice provider (free)?`;
  } else if (incomplete > 0) {
    title = 'Continue audiobook?';
    message = `${incomplete} section(s) haven't been narrated yet. Continue with your own voice provider (free)?`;
  } else {
    title = 'Audio is out of date';
    message = `${stale} section(s) have been edited since this audiobook was narrated on this Mac. Update with your own voice provider (free), or listen to the current audio.`;
  }

  const wantsUpdate = await confirmDialog({
    title,
    message,
    confirmLabel: 'Continue locally',
    cancelLabel: 'Listen anyway',
  });
  if (!wantsUpdate) return false;

  runLocalGeneration(id);

  return true;
}

/**
 * Drive a local BYO narration run with pill progress, then auto-play. The
 * pill's stop button cancels (see initAudioPlayer's onStop); the manifest
 * checkpoint after every node means a cancelled run resumes for free.
 */
function runLocalGeneration(id: string): void {
  generating = true;
  bar?.show();
  bar?.setGenerating(true);
  bar?.setStatus('Narrating on this Mac…');

  localGen = startLocalGeneration(id, (p) => {
    bar?.setStatus(`Narrating ${p.doneNodes} / ${p.totalNodes}`);
  });

  void localGen.done
    .then(async (p) => {
      const cancelled = localGen === null; // onStop cleared it
      localGen = null;
      generating = false;
      bar?.setGenerating(false);

      if (cancelled) return; // pill already hidden by onStop

      if (p.failedNodes.length > 0) {
        bar?.setStatus(`${p.failedNodes.length} section(s) failed — check your voice provider`);
      }

      const local = await loadLocalAudio(id);
      if (!local) {
        bar?.setStatus('No audio was generated — check your voice provider (⌘,)');

        return;
      }
      manifest = await toPlayerManifest(id, local);
      usingLocalAudio = true;
      await startPlayback(id);
    })
    .catch((e) => {
      localGen = null;
      generating = false;
      bar?.setGenerating(false);
      bar?.setStatus('Local narration failed — check your voice provider (⌘,)');
      log.error('audioPlayer: local generation failed', '/components/audioPlayer', e);
    });
}

async function startPlayback(id: string): Promise<void> {
  if (!manifest) return;
  if (!controller) controller = buildController(id);
  bar?.show();
  bar?.setGenerating(false);
  bar?.setSpeed(controller.getSettings().speed);
  bar?.setHighlightActive(controller.getSettings().highlight);
  const started = await controller.start(manifest);
  if (!started) {
    bar?.setStatus('No audio available yet.');
  }
}

function buildController(id: string): PlaybackController {
  // Source resolver: local disk (native shell) > encrypted-decrypt > server URL.
  const resolveSrc = usingLocalAudio
    ? localResolveSrc(id)
    : isBookEncrypted(id)
      ? async (filename: string) => (await import('./encryptedAudio')).getDecryptedAudioUrl(id, filename)
      : undefined;

  return new PlaybackController(id, {
    onStateChange: (state) => bar?.setPlaying(state === 'playing'),
    // Staleness was already decided at press-time (offerStaleUpdate) — the
    // playing pill stays clean.
    onEntryChange: (_entry: PlaylistEntry, index: number, total: number) => {
      bar?.setStatus(`${index + 1} / ${total}`);
      // Re-read the speed from the engine every paragraph so the pill's label
      // can never drift from what's actually playing (it used to be written
      // only on the button press, which is how "shows 1.5×, plays 1×" hid).
      bar?.setSpeed(controller?.getSpeed() ?? 1);
    },
    onFollowModeChange: (following) => bar?.setFollowVisible(!following),
    onFinished: () => {
      bar?.setStatus('');
      bar?.hide();
    },
    onAutoplayBlocked: () => {
      bar?.show();
      bar?.setPlaying(false);
      bar?.setStatus('Audio ready — press play');
    },
  }, resolveSrc);
}

function watchGeneration(id: string, playWhenDone: boolean): void {
  let beat = 0;
  let startedLive = false;
  let startingLive = false;
  let noneBeats = 0;

  pollGenerationProgress(
    id,
    (progress) => {
      // 'none' means no progress file exists. A few beats of it right after
      // dispatch is normal (worker pickup); a stretch of it means the run
      // never started (e.g. a crashed request left a stale lock) — stop
      // pretending, don't spin forever.
      if (progress.status === 'none') {
        noneBeats++;
        if (noneBeats >= 10) { // ~20s with no sign of life
          stopProgressPolling();
          generating = false;
          bar?.setGenerating(false);
          bar?.setStatus('Generation didn’t start — try again shortly.');
        }

        return;
      }
      noneBeats = 0;
      if (progress.status === 'generating' && !startedLive) {
        bar?.setStatus(progress.stage === 'preparing'
          ? 'Preparing text for narration…'
          : `Generating audio… ${progress.done_nodes ?? 0}/${progress.total_nodes ?? '?'} sections`);
      }
      if (!playWhenDone) return;

      // Play-while-generating: every other beat (~4s), refresh the manifest;
      // begin playback the moment the reader's position has audio (generation
      // runs in reading order), then keep extending the playlist while the
      // synthesizer works ahead of the listener.
      beat++;
      if (beat % 2 !== 0 || startingLive) return;
      startingLive = true;
      void (async () => {
        try {
          const fresh = await fetchAudioManifest(id);
          if (!fresh || Object.keys(fresh.nodes).length === 0) return;
          manifest = fresh;
          if (startedLive) {
            controller?.updatePlaylist(fresh);

            return;
          }
          if (!controller) controller = buildController(id);
          const started = await controller.start(fresh, /*onlyIfPositionCovered*/ true);
          if (started) {
            startedLive = true;
            // Stop button means "stop playback" again; generation keeps
            // running server-side and the poll keeps feeding the playlist.
            generating = false;
            bar?.setGenerating(false);
            bar?.setSpeed(controller.getSettings().speed);
            bar?.setHighlightActive(controller.getSettings().highlight);
          }
        } finally {
          startingLive = false;
        }
      })();
    },
    (progress) => {
      void (async () => {
        generating = false;
        bar?.setGenerating(false);
        manifest = await fetchAudioManifest(id);

        if (startedLive) {
          // Already listening — just hand the finished playlist over.
          if (manifest) controller?.updatePlaylist(manifest);

          return;
        }
        if (progress.status === 'failed') {
          // Surface the server's reason — a stalled run is resumable and the
          // message says so, which a bare "failed" hid.
          bar?.setStatus(progress.error ?? 'Audio generation failed.');

          return;
        }
        if (progress.status === 'cancelled') {
          bar?.setStatus('Audio generation cancelled.');

          return;
        }
        if (playWhenDone && manifest && Object.keys(manifest.nodes).length > 0) {
          await startPlayback(id);
        } else {
          bar?.setStatus(progress.status === 'partial' ? 'Audio ready (some sections failed).' : 'Audio ready.');
        }
      })();
    },
  );
}

async function cancelGeneration(id: string): Promise<void> {
  const csrf = await ensureCsrfToken();
  try {
    await drainResponse(await fetch(`/api/book-audio/${id}/cancel`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrf ?? '' },
      credentials: 'include',
    }));
  } catch { /* the poll's terminal beat still closes the bar */ }
  bar?.setStatus('Cancelling…');
}

/**
 * Show the settings-menu Listen button iff the player is live on this page
 * (reader) and this isn't a sub-book. Encrypted books DO show the button —
 * pressing it explains why narration isn't possible (an invisible button +
 * silent no-op left users baffled, especially since the E2EE flag can load
 * after this sync). Also called by settingsContainer after its innerHTML
 * resets restore the button's default `hidden`.
 */
export function syncListenButton(): void {
  const id = bookId();
  const button = document.getElementById('audioListenButton');
  if (button) button.hidden = !active || !id || id.includes('/');
}

export function initAudioPlayer(): void {
  active = true;
  installAudioTraceGlobal(); // window.__audioTrace — the stall post-mortem
  syncListenButton();

  bar = new PlayerBar({
    onPlayPause: () => void handlePlayPress(),
    onStop: () => {
      const id = bookId();
      // Local BYO narration: cancel the loop (manifest checkpoint keeps
      // everything already narrated — a later run resumes via hash-skip).
      if (localGen) {
        localGen.cancel();
        localGen = null; // signals the .then() that this was a cancel
        generating = false;
        bar?.setGenerating(false);
        bar?.hide();

        return;
      }
      if (generating && id) {
        void cancelGeneration(id);

        return; // the poll's terminal 'cancelled' beat updates the bar
      }
      controller?.stop();
      bar?.hide();
    },
    onRestart: () => void controller?.restartFromTop(),
    onPrev: () => void controller?.previous(),
    onNext: () => void controller?.next(),
    onSpeed: () => {
      if (controller) bar?.setSpeed(controller.cycleSpeed());
    },
    onHighlightToggle: () => {
      if (!controller) return;
      const enabled = !controller.getSettings().highlight;
      controller.setHighlightEnabled(enabled);
      bar?.setHighlightActive(enabled);
    },
    onResumeFollow: () => controller?.resumeFollowing(),
  });

  // The pill's markup is static blade that persists across SPA navs, so the
  // drag listeners MUST be torn down in destroy — same reason as PlayerBar.
  drag = initPlayerDrag();

  log.init('audioPlayer initialized', '/components/audioPlayer');
  verbose.init('audioPlayer: listen button synced', '/components/audioPlayer');
}

export function destroyAudioPlayer(): void {
  active = false;
  syncListenButton(); // home/user share the settings panel — hide there
  stopProgressPolling();
  localGen?.cancel(); // checkpointed after every node — nothing is lost
  localGen = null;
  usingLocalAudio = false;
  controller?.destroy();
  controller = null;
  manifest = null;
  generating = false;
  bar?.destroy(); // removes its DOM listeners — the pill markup persists across SPA navs
  bar = null;
  drag?.destroy(); // ditto — the moved POSITION is left applied, only listeners go
  drag = null;
  busy = false;
  // Revoke any decrypted audio blob URLs (encrypted-book playback).
  void import('./encryptedAudio').then(({ clearAudioBlobCache }) => clearAudioBlobCache());
}
