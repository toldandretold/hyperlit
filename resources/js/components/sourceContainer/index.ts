// SourceContainerManager — coordinator for the #source-container modal that the
// #cloudRef button opens. Owns the core lifecycle (open/close/animation +
// listener wiring) inline and delegates every concern method to its sibling
// module (downloads / editForm / visibilityControl / creatorTools/* / aiReview/*).
// The class is the single dispatch hub: extracted functions take this instance
// as `self` and call peers via `self.*`, so the only static edges are
// index → submodules → leaves (acyclic). The default export is the singleton
// `sourceManager`; the #cloudRef trigger lives in ../cloudRef/cloudRefButton.
import { ContainerManager } from "../utilities/containerManager";
import { book } from "../../app";
import { buildSourceHtml } from "./buildSourceHtml";
import { perfMark, perfMeasure } from "../../utilities/perfMarks";
import { initAudiobookDownload } from "./audiobookDownload";
import { initOriginalPdfDownload } from "./originalPdfDownload";
import { initBookTranslation } from "./bookTranslation";
import { initBookVersions } from "./bookVersions";
import { closeTranslationVizOverlay } from "./translationViz";
import { exportBookAsMarkdown, exportBookAsDocxStyled, exportBookAsEpub, downloadAllForBook } from "./downloads";
import {
  handleEditClick, showEditForm, populateEditForm, showOptionalFieldsForType,
  populateFieldsFromBibtex, cleanUrl, validateUrl, expandForEditForm,
  setupEditFormListeners, saveEditForm, commitEditForm, hideEditForm, handleFormSubmit,
  syncLibraryRecordToBackend, collectFormData, refreshCitationDisplay,
} from "./editForm";
import { attachVisibilityControlListeners } from "./visibilityControl";
import { initReaderActions } from "./readerActions";
import { loadCreatorTools } from "./creatorTools/index";
import { loadSlugSection } from "./creatorTools/slugSection";
import { loadVersionHistory } from "./creatorTools/versionHistory";
import { loadReconvertInfo, handleReconvert, _awaitReconvert } from "./creatorTools/reconvert";
import { handleReupload } from "./creatorTools/reupload";
import { handleDeleteBook } from "./creatorTools/deleteBook";
import { loadHarvestSection, handleHarvestNetwork, startHarvestPolling, stopHarvestPolling, pollHarvestStatus } from "./creatorTools/harvestNetwork";
import { loadToolsDrawer } from "./toolsDrawer";
import { handleCommonsFeedback } from "./commonsFeedback";
import { openHarvestVizOverlay, closeHarvestVizOverlay, fetchHarvestMap, renderHarvestViz } from "./creatorTools/harvestViz";
import { loadAiReviewStatus, setAiReviewState, handleAiReviewGenerate, openAiReviewConfirm, ensureAiReviewLivePanel } from "./aiReview/index";
import { handleCheckSource, wireSourceStatus, wireSourceActions } from "./checkSource";
import { handleAutoMetadata, handleAutoMetadataAi, applyAutoMetadata } from "./autoMetadata/index";
import { startAiReviewPolling, stopAiReviewPolling, pollAiReviewStatus } from "./aiReview/polling";
import { openAiReviewVizOverlay, closeAiReviewVizOverlay, fetchPipelineMap, renderPipelineViz, syncPipelineHighlights } from "./aiReview/pipelineViz";

export class SourceContainerManager extends (ContainerManager as any) {
  constructor(containerId: any, overlayId: any, buttonId: any, frozenContainerIds: any = []) {
    super(containerId, overlayId, buttonId, frozenContainerIds);
    this.setupSourceContainerStyles();
    this.isAnimating = false;
    this.button = document.getElementById(buttonId);
    this.isInEditMode = false; // Track if we're currently in edit mode
    this.audiobookDownload = null; // set by attachInternalListeners
    this.originalPdfDownload = null; // likewise
    this.bookTranslation = null; // likewise
    this.bookVersions = null; // likewise
  }

  rebindElements() {
    // Call the parent rebindElements first
    super.rebindElements();

    // Reapply styles after finding new DOM elements
    this.setupSourceContainerStyles();
  }

  // Override parent's closeOnOverlayClick — always close (auto-save handled by closeContainer)
  async closeOnOverlayClick() {
    await this.closeContainer();
  }

  setupSourceContainerStyles() {
    // CSS handles all styling - this method kept for compatibility
    // but no longer sets inline styles
  }

  /**
   * Wire the freshly built panel AND start its live sections. Called once per
   * build (openContainer). A library-card save does NOT come back through here:
   * it swaps the card in place (editForm.refreshCitationDisplay) and calls only
   * wireListeners(), because the live sections (audiobook / PDF / translation /
   * versions / likes / AI review / reconvert) don't depend on the card and
   * re-requesting them on every save was most of what made saving feel slow.
   */
  attachInternalListeners() {
    this.wireListeners();
    this.startLiveSections();
  }

  /**
   * Fire the panel's post-open status reads. Each one lands in a slot that was
   * reserved from the first frame (dimmed download buttons), the collapsed
   * Tools drawer, or the bottom of the panel (Versions) — never above or
   * beside something a reader may already be reaching for.
   */
  startLiveSections() {
    // The audiobook button owns its own state machine (pending / unnarrated /
    // busy with a readout / ready) and polls the server, so it gets a handle
    // rather than a bare listener. Re-created whenever the HTML is rebuilt —
    // tear the previous one down or its poll timer outlives its button.
    this.audiobookDownload?.destroy();
    this.audiobookDownload = initAudiobookDownload(this.container, book, {
      // "Not narrated yet" is a way IN, not a dead end: hand over to the
      // audio player's own create flow (price + confirm), whose dialog opens
      // OVER the panel. The panel steps aside only once the user accepts —
      // a mis-press answered "Cancel" loses them nothing.
      onNarrate: () => {
        void import("../audioPlayer/index").then((m) => m.openAudioPlayer({
          onProceed: () => { if (this.isOpen) void this.closeContainer(); },
        }));
      },
    });
    // The original-PDF button holds its slot dimmed until one HEAD probe says
    // whether the file exists; same handle lifecycle.
    this.originalPdfDownload?.destroy();
    this.originalPdfDownload = initOriginalPdfDownload(this.container, book);
    // Same lifecycle for the Translate section (it polls a running job).
    this.bookTranslation?.destroy();
    this.bookTranslation = initBookTranslation(this.container, book);
    // And the Versions rail (one lazy fetch; renders only when there is
    // another visible edition of this work).
    this.bookVersions?.destroy();
    this.bookVersions = initBookVersions(this.container, book);

    // Maintainer loop: for NON-owners this is the only loadReconvertInfo call
    // (Creator Tools never render) — it self-gates on the server's
    // canAdminReconvert, so ordinary readers see nothing.
    if (!this.container.querySelector('#creator-tools-section')) {
      this.loadReconvertInfo();
    }

    this.loadAiReviewStatus();
  }

  /** Attach every click/keyboard listener. Idempotent (per-element flags) and fetch-free. */
  wireListeners() {
    const mdBtn = this.container.querySelector("#download-md");
    const docxBtn = this.container.querySelector("#download-docx");
    const editBtn = this.container.querySelector("#edit-source");

    if (mdBtn && !mdBtn._listenerAttached) {
      mdBtn._listenerAttached = true;
      mdBtn.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        exportBookAsMarkdown(book);
      });
    }
    if (docxBtn && !docxBtn._listenerAttached) {
      docxBtn._listenerAttached = true;
      docxBtn.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        exportBookAsDocxStyled(book);
      });
    }
    const epubBtn = this.container.querySelector("#download-epub");
    if (epubBtn && !epubBtn._listenerAttached) {
      epubBtn._listenerAttached = true;
      epubBtn.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        exportBookAsEpub(book);
      });
    }
    const downloadAllBtn = this.container.querySelector("#download-all");
    if (downloadAllBtn && !downloadAllBtn._listenerAttached) {
      downloadAllBtn._listenerAttached = true;
      downloadAllBtn.addEventListener("click", async (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        await downloadAllForBook(downloadAllBtn, book);
      });
    }
    if (editBtn && !editBtn._listenerAttached) {
      editBtn._listenerAttached = true;
      editBtn.addEventListener("click", () => this.handleEditClick());
    }

    // Unified visibility control (Public / Private / Encrypted)
    attachVisibilityControlListeners(this);

    // Like + add-to-shelf pair (bottom-left corner)
    initReaderActions(this);

    // Creator tools toggle (lazy-load on first expand)
    // Guard against duplicate listeners from hideEditForm → attachInternalListeners
    const creatorToolsToggle = this.container.querySelector("#creator-tools-toggle");
    if (creatorToolsToggle && !creatorToolsToggle._listenerAttached) {
      creatorToolsToggle._listenerAttached = true;
      creatorToolsToggle.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        const content = this.container.querySelector("#creator-tools-content");
        if (!content) return;
        const isExpanded = content.style.display !== 'none';
        content.style.display = isExpanded ? 'none' : 'block';
        creatorToolsToggle.classList.toggle('expanded', !isExpanded);
        if (!isExpanded) {
          if (!this._creatorToolsLoaded) {
            this.loadCreatorTools();
          }
          // Scroll so the expanded content is visible
          setTimeout(() => {
            content.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          }, 50);
        }
      });
    }

    // Tools — collapsed by default. It holds everything whose availability
    // needs a server answer (Translate, AI citation review, the harvester, an
    // admin's reconvert), so those answers arrive inside a closed drawer
    // instead of shoving the panel around. Lazy-builds the harvester on first
    // expand (the AI-review elements inside are wired by the shared
    // #ai-review-* handlers below regardless of expand state).
    const toolsToggle = this.container.querySelector("#tools-toggle");
    if (toolsToggle && !toolsToggle._listenerAttached) {
      toolsToggle._listenerAttached = true;
      toolsToggle.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        const content = this.container.querySelector("#tools-content");
        if (!content) return;
        const isExpanded = content.style.display !== 'none';
        content.style.display = isExpanded ? 'none' : 'block';
        toolsToggle.classList.toggle('expanded', !isExpanded);
        toolsToggle.setAttribute('aria-expanded', String(!isExpanded));
        if (!isExpanded) {
          this.loadToolsDrawer();
          setTimeout(() => { content.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }, 50);
        }
      });
    }

    // Commons conversion-feedback note ("Report an issue"), in the Librarian section.
    const feedbackBtn = this.container.querySelector("#commons-feedback-btn");
    if (feedbackBtn && !feedbackBtn._listenerAttached) {
      feedbackBtn._listenerAttached = true;
      feedbackBtn.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        handleCommonsFeedback();
      });
    }

    // Idle AI-review button → open the confirm popup (pricing + rescan), the
    // same shape as the harvester. Completed/reviewing states rebind/disable it.
    const aiReviewBtn = this.container.querySelector("#ai-review-btn");
    if (aiReviewBtn && !aiReviewBtn.disabled && !aiReviewBtn._listenerAttached) {
      aiReviewBtn._listenerAttached = true;
      aiReviewBtn.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        this.openAiReviewConfirm();
      });
    }

    // The "?" about-toggle (mirrors the harvester's).
    const aiInfoToggle: any = this.container.querySelector('.ai-review-info-toggle');
    const aiInfoDetail: any = this.container.querySelector('.ai-review-info-detail');
    if (aiInfoToggle && aiInfoDetail && !aiInfoToggle._listenerAttached) {
      aiInfoToggle._listenerAttached = true;
      const toggle = () => {
        const open = aiInfoDetail.style.display !== 'none';
        aiInfoDetail.style.display = open ? 'none' : 'block';
        aiInfoToggle.setAttribute('aria-expanded', String(!open));
      };
      aiInfoToggle.addEventListener('click', (e: any) => { e.stopPropagation(); toggle(); });
      aiInfoToggle.addEventListener('keydown', (e: any) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    }


    // The wand: fills title/author/year from the text so the card — and then
    // [check source], which refuses an "Untitled" title — can actually work.
    // The proposal card's own buttons are wired when the card renders, not
    // here: they are destroyed on every re-render and would leak listeners.
    const autoMetaBtn: any = this.container.querySelector("#auto-meta-btn");
    if (autoMetaBtn && !autoMetaBtn._listenerAttached) {
      autoMetaBtn._listenerAttached = true;
      autoMetaBtn.addEventListener("click", (e: any) => {
        e.preventDefault();
        e.stopPropagation();
        this.handleAutoMetadata();
      });
    }

    // Delegated wiring for the verification-category pills (each expands its explanation).
    // Attached to the section element, which persists across the verify re-render.
    const sourceStatusSection = this.container.querySelector("#check-source-section");
    if (sourceStatusSection) {
      wireSourceStatus(sourceStatusSection);
      // [check source] + unlink — delegated, so both survive the section's innerHTML re-renders.
      wireSourceActions(this, sourceStatusSection);
    }

  }

  /**
   * Resolve an open/close animation: clear `isAnimating` (and run `onSettle`) on
   * EITHER the container's own `transitionend` OR a duration fallback, and cancel
   * any settle still pending from a previous (interrupted) animation so its
   * callback can't later flip `isAnimating` / add `.hidden` under a newer one.
   */
  _settleAnimation(onSettle?: any) {
    if (this._cancelSettle) this._cancelSettle();

    let done = false;
    const teardown = () => {
      this.container.removeEventListener("transitionend", onEnd);
      clearTimeout(timer);
      this._cancelSettle = null;
    };
    const settle = () => {
      if (done) return;
      done = true;
      teardown();
      if (onSettle) onSettle();
      this.isAnimating = false;
    };
    const onEnd = (e: any) => { if (e.target === this.container) settle(); };
    this.container.addEventListener("transitionend", onEnd);
    // > the 0.3s `transition: transform` in containers.css.
    const timer = setTimeout(settle, 400);
    this._cancelSettle = () => { done = true; teardown(); };
  }

  async openContainer() {
    if (this.isAnimating || !this.container) return;
    this.isAnimating = true;
    perfMark('source-open-start');

    this._creatorToolsLoaded = false;
    this._toolsLoaded = false;

    const html = await buildSourceHtml(book);
    this.container.innerHTML = html;

    this.attachInternalListeners();

    // CSS handles all positioning and animation
    this.container.classList.remove("hidden");
    this.isOpen = true;
    (window as any).activeContainer = this.container.id;
    this.updateState(); // Adds .open class via parent's updateState()
    this._engageFocusTrap(); // base ContainerManager: Tab trap + Escape + focus restore
    perfMark('source-open-shown');
    perfMeasure('source-open', 'source-open-start', 'source-open-shown');

    this._settleAnimation();
  }

  async closeContainer() {
    // Honour a close even while the open animation is still in flight: gate on
    // isOpen (set synchronously by open/close) rather than isAnimating.
    if (!this.container || !this.isOpen) return;

    if (this.isInEditMode) {
      // Commit WITHOUT waiting: the card is collected synchronously, the form
      // hides, and the IndexedDB write + server upsert finish in the
      // background — the panel slides out now, not after a round trip.
      void this.commitEditForm();
    }

    this.isAnimating = true;

    // Clear inline styles left behind by a resize drag (width/right/left/transform set
    // with !important by ContainerDragger). Removing `.open` then waiting for
    // transitionend to add `.hidden`; an inline transform would pin the panel
    // on-screen, so we clear inline styles first. Mirrors the base
    // ContainerManager.closeContainer() inline-clear. The resized width is
    // reapplied on reopen from the containerCustomizer stylesheet.
    const cs = this.container.style;
    cs.transform = '';
    cs.width = '';
    cs.maxWidth = '';
    cs.left = '';
    cs.right = '';
    cs.top = '';
    cs.bottom = '';

    this.stopAiReviewPolling();
    this.stopHarvestPolling();
    this.audiobookDownload?.destroy(); // its poll timer must not outlive the panel
    this.audiobookDownload = null;
    this.originalPdfDownload?.destroy();
    this.originalPdfDownload = null;
    this.bookTranslation?.destroy();
    this.bookTranslation = null;
    this.bookVersions?.destroy();
    this.bookVersions = null;
    this.closeHarvestVizOverlay();
    closeTranslationVizOverlay(); // the RUN keeps going (module-level watch)
    this.isOpen = false;
    (window as any).activeContainer = "main-content";
    this.updateState(); // Removes .open class via parent's updateState()
    this._releaseFocusTrap();

    this._settleAnimation(() => this.container.classList.add("hidden"));
  }

  // ── Delegators ────────────────────────────────────────────────────────────
  // Each concern method's body lives in its sibling module as a function taking
  // `self`; these thin wrappers are the dispatch table so peer calls (self.*)
  // resolve back here regardless of which module they originated in.

  // editForm
  handleEditClick() { return handleEditClick(this); }
  showEditForm() { return showEditForm(this); }
  populateEditForm(record: any) { return populateEditForm(this, record); }
  showOptionalFieldsForType(type: any, record?: any) { return showOptionalFieldsForType(this, type, record); }
  populateFieldsFromBibtex() { return populateFieldsFromBibtex(this); }
  cleanUrl(url: any) { return cleanUrl(this, url); }
  validateUrl(value: any) { return validateUrl(this, value); }
  expandForEditForm() { return expandForEditForm(this); }
  setupEditFormListeners(record: any) { return setupEditFormListeners(this, record); }
  saveEditForm() { return saveEditForm(this); }
  commitEditForm() { return commitEditForm(this); }
  hideEditForm() { return hideEditForm(this); }
  handleFormSubmit(originalRecord: any) { return handleFormSubmit(this, originalRecord); }
  syncLibraryRecordToBackend(libraryRecord: any) { return syncLibraryRecordToBackend(this, libraryRecord); }
  collectFormData() { return collectFormData(this); }
  refreshCitationDisplay() { return refreshCitationDisplay(this); }
  /**
   * Rebuild the WHOLE panel and restart its live sections — for changes that
   * reach beyond the library card (a source verified/unlinked, a harvest that
   * minted new versions). A card save uses refreshCitationDisplay instead.
   */
  async rebuildPanel() {
    if (!this.container || !this.isOpen) return;
    this._creatorToolsLoaded = false;
    this._toolsLoaded = false;
    this.container.innerHTML = await buildSourceHtml(book);
    this.attachInternalListeners();
  }

  // checkSource
  handleCheckSource() { return handleCheckSource(this); }

  // autoMetadata (the wand). Cast at the boundary because the class extends
  // `ContainerManager as any`, so `container` is not on its declared type —
  // the autoMetadata modules state what they need (PanelHost) rather than
  // taking `any` and losing the check on their own side.
  handleAutoMetadata() { return handleAutoMetadata(this as any); }
  handleAutoMetadataAi(localProposal?: any) { return handleAutoMetadataAi(this as any, localProposal); }
  applyAutoMetadata(proposal: any) { return applyAutoMetadata(this as any, proposal); }

  // creatorTools
  loadCreatorTools() { return loadCreatorTools(this); }
  loadSlugSection() { return loadSlugSection(this); }
  loadVersionHistory() { return loadVersionHistory(this); }
  loadReconvertInfo() { return loadReconvertInfo(this); }
  handleReconvert() { return handleReconvert(this); }
  _awaitReconvert(result: any, bookId: any, progressUI: any) { return _awaitReconvert(this, result, bookId, progressUI); }
  handleReupload(file: any) { return handleReupload(this, file); }
  handleDeleteBook() { return handleDeleteBook(this); }

  // harvestNetwork (Source Network Harvester)
  loadHarvestSection() { return loadHarvestSection(this); }
  loadToolsDrawer() { return loadToolsDrawer(this); }
  handleHarvestNetwork() { return handleHarvestNetwork(this); }
  startHarvestPolling(intervalMs?: any) { return startHarvestPolling(this, intervalMs); }
  stopHarvestPolling() { return stopHarvestPolling(this); }
  pollHarvestStatus() { return pollHarvestStatus(this); }
  openHarvestVizOverlay() { return openHarvestVizOverlay(this); }
  closeHarvestVizOverlay() { return closeHarvestVizOverlay(this); }
  fetchHarvestMap() { return fetchHarvestMap(this); }
  renderHarvestViz(harvest: any) { return renderHarvestViz(this, harvest); }

  // aiReview
  handleAiReviewGenerate(force?: boolean) { return handleAiReviewGenerate(this, force); }
  openAiReviewConfirm() { return openAiReviewConfirm(this); }
  loadAiReviewStatus() { return loadAiReviewStatus(this); }
  setAiReviewState(state: any, currentStep?: any, opts?: any) { return setAiReviewState(this, state, currentStep, opts); }
  ensureAiReviewLivePanel() { return ensureAiReviewLivePanel(this); }
  startAiReviewPolling(intervalMs?: any) { return startAiReviewPolling(this, intervalMs); }
  stopAiReviewPolling() { return stopAiReviewPolling(this); }
  pollAiReviewStatus() { return pollAiReviewStatus(this); }
  openAiReviewVizOverlay() { return openAiReviewVizOverlay(this); }
  closeAiReviewVizOverlay() { return closeAiReviewVizOverlay(this); }
  fetchPipelineMap() { return fetchPipelineMap(this); }
  renderPipelineViz(pipeline: any) { return renderPipelineViz(this, pipeline); }
  syncPipelineHighlights(bookId: any) { return syncPipelineHighlights(this, bookId); }
}

// This instance is created only ONCE.
const sourceManager: any = new SourceContainerManager(
  "source-container",
  "source-overlay",
  "cloudRef",
  ["main-content"]
);
export default sourceManager;

// Destroy function for cleanup during navigation
export function destroySourceManager() {
  if (sourceManager) {
    sourceManager.destroy();
    return true;
  }
  return false;
}
