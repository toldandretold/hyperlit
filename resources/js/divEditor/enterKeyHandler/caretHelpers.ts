/**
 * Caret/paragraph helpers for the Enter-key handler — caret scrolling and the
 * "create a new paragraph after this block" routine. Extracted from
 * enterKeyHandler.js (module-level functions; no `this`).
 */
import { book } from '../../app';
import { ensureNodeHasValidId, setElementIds } from '../../utilities/idHelpers';
import { queueNodeForSave } from '../editorState';
import { verbose } from '../../utilities/logger';
import { BLOCK_ELEMENT_SELECTOR } from '../../utilities/blockElements';
import { ensureCaretVisible, isElementVisibleInReader } from '../../scrolling/caretVisibility';

// A <p> may not contain block-level content: `<p><ul>…</ul></p>` survives in the
// live DOM (moves never re-parse) but collapses to an EMPTY node on the next
// parse — reload, DOMPurify, the integrity read-back (the invalid-nesting
// data-loss class; report book_1788217034868). `li` is added because a bare
// extracted <li> is just as illegal in a <p> and isn't in the block set.
const P_ILLEGAL_CHILD_SELECTOR = `${BLOCK_ELEMENT_SELECTOR}, li`;

/**
 * Helper: is the element inside the reader's VISIBLE band (the wrapper is the scroller, its edges
 * are clipped and the edit toolbar / keyboard cover its foot — `window` is the wrong yardstick).
 */
export function isElementInViewport(el: HTMLElement): boolean {
  return isElementVisibleInReader(el);
}

/**
 * Helper: keep the caret visible — scrolls the reader wrapper only when the caret is outside the
 * visible band, and only by the overshoot. The band logic lives in scrolling/caretVisibility.ts
 * (one definition, shared with KeyboardManager's typing follow).
 */
export function scrollCaretIntoView(): void {
  // Deferred callers (moveCaretTo's 50ms settle timer) can outlive the page —
  // in vitest that timer fires after the jsdom environment is torn down and
  // `document` no longer exists, crashing the whole run as an uncaught error.
  if (typeof document === 'undefined') return;
  const delta = ensureCaretVisible('smooth');
  if (delta) verbose.content(`caret off-screen → scrolled ${Math.round(delta)}px`, 'divEditor/enterKeyHandler/caretHelpers.ts');
}

/**
 * Helper: Move the caret to (node, offset), then scroll it into view
 */
export function moveCaretTo(node: Node, offset = 0): void {
  const sel = document.getSelection()!;
  const r = document.createRange();
  r.setStart(node, offset);
  r.collapse(true);
  sel.removeAllRanges();
  sel.addRange(r);
  // Delay scroll to ensure DOM has settled
  setTimeout(scrollCaretIntoView, 50);
}

/**
 * Helper: Create and insert a new paragraph after blockElement
 */
export function createAndInsertParagraph(blockElement: HTMLElement, chunkContainer: any, content: any, selection: any): HTMLElement | null {
  // 1. PROACTIVELY FIX THE SOURCE ELEMENT
  ensureNodeHasValidId(blockElement);
  if (!blockElement.id) {
    console.error("FATAL: Could not assign an ID to the source block element. Aborting paragraph creation.", blockElement);
    return null;
  }

  // 2. Create the new paragraph
  const newParagraph = document.createElement('p');

  // 3. Handle content
  if (content) {
    const nodes = content.nodeType === Node.DOCUMENT_FRAGMENT_NODE
      ? Array.from(content.childNodes)
      : [content];

    // MOVE the extracted nodes into the new paragraph — do NOT clone them.
    // cloneNode(true) copies a <mark>/<u> highlight's attributes (including the
    // data-listener-attached / data-hypercite-listener guard flags) but NOT its
    // event listeners, leaving a highlight that LOOKS wired up yet is unclickable.
    // These nodes came from extractContents() and are referenced nowhere else, so
    // moving them is safe and preserves their real click/hover listeners.
    nodes.forEach((node: any) => {
      if (node.nodeType === Node.ELEMENT_NODE && node.tagName === 'P') {
        // Unwrap a nested <p> (extractContents clones the partially-selected
        // source paragraph) by moving its children, not the wrapper.
        Array.from(node.childNodes).forEach((child: any) => {
          newParagraph.appendChild(child);
        });
      } else {
        newParagraph.appendChild(node);
      }
    });
  } else {
    const br = document.createElement('br');
    newParagraph.appendChild(br);
  }

  // 3.5. The extracted fragment can carry block-level nodes (splitting a <div>,
  // or a source block that already held a list). Those may not live inside a
  // <p> — re-home everything in a <div> so the node survives its next parse.
  let newBlock: HTMLElement = newParagraph;
  if (newParagraph.querySelector(P_ILLEGAL_CHILD_SELECTOR)) {
    const div = document.createElement('div');
    while (newParagraph.firstChild) div.appendChild(newParagraph.firstChild);
    newBlock = div;
  }

  // 4. SIMPLIFIED AND UNIFIED ID GENERATION
  const container = blockElement.closest('.chunk') || blockElement.parentNode!;

  // Find the next element with a numeric ID
  let nextElement = blockElement.nextElementSibling;
  while (nextElement && (!nextElement.id || !/^\d+(\.\d+)?$/.test(nextElement.id))) {
    nextElement = nextElement.nextElementSibling;
  }

  // ALWAYS use setElementIds to set both id and data-node-id
  const nextElementId = nextElement ? nextElement.id : null;
  setElementIds(newBlock, blockElement.id, nextElementId, book);

  // 5. Insert the paragraph at the correct position in the DOM
  if (blockElement.nextSibling) {
    container.insertBefore(newBlock, blockElement.nextSibling);
  } else {
    container.appendChild(newBlock);
  }

  // Always queue new paragraph for save — don't rely solely on MutationObserver,
  // which gets blocked during chunk overflow
  queueNodeForSave(newBlock.id, 'add');

  // Check if renumbering was flagged during ID generation
  if ((window as any).__pendingRenumbering) {
    console.log('🔄 Renumbering flagged - triggering renumbering');

    // Import and trigger renumbering
    import('../../utilities/IDfunctions').then(({ triggerRenumberingWithModal }) => {
      triggerRenumberingWithModal(0).catch((err: any) => {
        console.error('Background renumbering failed:', err);
      });
    });

    // Clear the flag
    (window as any).__pendingRenumbering = false;
  }

  verbose.content(`Created new paragraph with ID ${newBlock.id} after ${blockElement.id}`, 'divEditor/enterKeyHandler.js');

  // 6. Move cursor and scroll
  const target = newBlock.firstChild?.nodeType === Node.TEXT_NODE
    ? newBlock.firstChild
    : newBlock;
  moveCaretTo(target, 0);

  return newBlock;
}
