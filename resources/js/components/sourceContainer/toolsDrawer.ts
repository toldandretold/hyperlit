// "Tools" — the source panel's collapsible drawer (formerly "Research
// Workflows"). It is the home for everything whose availability needs a SERVER
// ANSWER after the panel opens:
//   - Translate (bookTranslation.ts reveals it once /api/book-translation says
//     this book can be translated),
//   - AI Citation Review + the Knowledge Commons Harvester (owner's own book, or
//     any viewer of an owner-less COMMONS book — requester-pays, everyone
//     benefits, like the audiobook),
//   - an admin's Reconvert on someone else's book (loadReconvertInfo seats it
//     in #tools-admin-slot when the server says canAdminReconvert).
// Collapsed by default, so those late answers land inside a closed drawer
// instead of pushing buttons around under a reader's finger. Pinned by
// tests/e2e/specs/sourceContainer (stabilitySuite).
//
// Wiring reuses the existing id-based handlers: the AI-review elements
// (#ai-review-*) are attached by SourceContainerManager.wireListeners wherever
// they appear; the harvest section is built lazily by loadHarvestSection on
// first expand (mirrors Creator Tools).
import { aiReviewSectionHtml } from './aiReview/section';
import { getAuthContextSync } from '../../utilities/auth/session';

// Keep in sync with App\Services\CanonicalVersions\AutoVersionResolver.
const SYSTEM_CREATOR = 'canonicalizer_v1';
const SYSTEM_CONVERSION_METHODS = ['pdf_ocr_auto_raw', 'jats_fulltext', 'paste_engine_html', 'ar5iv_html'];

/** A commons book = an owner-less, system-created auto-version of a canonical work. */
export function isCommonsBook(record: any): boolean {
  if (!record) return false;
  if (record.creator === SYSTEM_CREATOR) return true;
  return SYSTEM_CONVERSION_METHODS.includes(record.conversion_method);
}

const CHEVRON_SVG = `<svg class="tools-chevron" xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <polyline points="6 9 12 15 18 9"></polyline>
      </svg>`;

/** The Translate section — hidden until bookTranslation.ts hears it can run. */
function translateSectionHtml(): string {
  return `
    <!-- Translate this book (Chinese ↔ English, into a new copy whose
         visibility inherits the original's). Rendered hidden;
         bookTranslation.ts reveals it when this book can be translated,
         and drives its states. -->
    <div id="book-translation-section" style="margin-top: 10px;" hidden>
      <h3>Translate</h3>
      <button type="button" class="book-translation-btn"></button>
      <a class="book-translation-open" hidden></a>
      <p class="book-translation-note" aria-live="polite"></p>
    </div>`;
}

/** AI review + harvester: owner's own book, or any viewer of a commons book. */
function pipelineToolsHtml(record: any, canEdit: boolean): string {
  const commons = isCommonsBook(record);
  if (!commons && !canEdit) return '';

  const isLoggedIn = getAuthContextSync()?.isLoggedIn;
  // Always render both tools (each under its own heading). When logged out the
  // buttons render dimmed and a click routes to login — the same behaviour as
  // trying to import a PDF while anonymous.
  const loginHint = isLoggedIn ? '' :
    `<p style="font-size: var(--sc-12); color: var(--color-text-faint); margin: 6px 0 0;">Log in to run these on this commons text.</p>`;
  // Commons: anyone can enrich it. Owned book: the owner enriches their own
  // text (results still benefit every reader).
  const intro = commons
    ? 'These tools use AI-integrated data pipelines to certify and import sources. They rely on external services, so are not free. But because this open-access book is part of the digital commons, the results are cumulative and benefit everyone. Please report any issues to fml@hyperlit.io'
    : 'These tools use AI-integrated data pipelines to certify and import sources. They rely on external services, so are not free.';

  return `
      <p class="tools-intro" style="font-size: var(--sc-11); color: var(--color-text-faint); margin: 12px 0 6px; line-height: 1.5;">${intro}</p>
      ${aiReviewSectionHtml(record)}
      <h3 style="margin-top: 15px;">Knowledge Commons Harvester</h3>
      <div id="harvest-network-section"></div>
      ${loginHint}`;
}

/**
 * The Tools drawer HTML. Rendered for every real, readable book (Translate is
 * offered to any reader) and for owners/commons books regardless (their
 * pipeline tools). Returns '' when there is nothing it could ever hold.
 */
export function toolsSectionHtml(record: any, canEdit: boolean, readableRealBook: boolean): string {
  const pipeline = pipelineToolsHtml(record, canEdit);
  if (!readableRealBook && !pipeline) return '';

  return `<div id="tools-section" style="margin-top: 15px; padding-top: 15px;">
    <button type="button" id="tools-toggle" aria-expanded="false" aria-controls="tools-content">
      <span>Tools</span>
      ${CHEVRON_SVG}
    </button>
    <div id="tools-content" style="display: none;">
      ${readableRealBook ? translateSectionHtml() : ''}
      ${pipeline}
      <div id="tools-admin-slot"></div>
      <p class="tools-empty" style="font-size: var(--sc-12); color: var(--color-text-faint); margin: 8px 0 0;" hidden>No tools are available for this book.</p>
    </div>
  </div>`;
}

/** First expand: build the harvester (if this drawer has one) and settle the empty note. */
export function loadToolsDrawer(self: any): void {
  const content: HTMLElement | null = self.container.querySelector('#tools-content');
  if (content) {
    // Anything visible besides the empty note? (Translate / reconvert reveal
    // themselves late, so this is asked on every expand, not once.)
    const empty = content.querySelector<HTMLElement>('.tools-empty');
    const hasTool = [...content.children].some((el) =>
      el !== empty && !(el as HTMLElement).hidden && (el.id !== 'tools-admin-slot' || el.childElementCount > 0));
    if (empty) empty.hidden = hasTool;
  }

  if (self._toolsLoaded) return;
  if (!self.container.querySelector('#harvest-network-section')) return; // no pipeline tools here
  self._toolsLoaded = true;
  self.loadHarvestSection();
}
