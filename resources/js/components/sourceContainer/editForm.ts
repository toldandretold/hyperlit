// Edit-library-card form for the source container (#edit-form-container and the
// #edit-* fields): show/hide, populate from the library record, type-specific
// optional fields, BibTeX paste/drop autofill, URL cleaning/validation, and
// save (IndexedDB + backend upsert). Each function takes the
// SourceContainerManager instance as `self`; the class delegates to these and
// is the single dispatch hub, so peer calls go through `self.*`.
import { openDatabase, prepareLibraryForIndexedDB, cleanLibraryItemForStorage } from '../../indexedDB/index';
import { advanceBaseTimestamp, forgetAutoDerivedTitle } from '../../indexedDB/core/library';
import type { LibraryRecord } from '../../indexedDB/types';
import { generateBibtexFromForm, bibtexAutofillValues } from '../../utilities/bibtexProcessor';
import { book } from '../../app';
import { getRecord } from './helpers';
import { buildSourceHtml } from './buildSourceHtml';
import { log, verbose } from '../../utilities/logger';
import { perfMark, perfMeasure } from '../../utilities/perfMarks';
import { showSourcePanelToast } from '../toast/toast';
import { collectLicenseFields, populateLicenseFields, wireLicenseFields } from './licensePicker';

export async function handleEditClick(self: any) {
  // Toggle: if already editing, the press is "save and close the form". The
  // form goes away NOW; the write finishes in the background (commitEditForm).
  if (self.isInEditMode) {
    void self.commitEditForm();
    return;
  }

  // Answer the press in the SAME task, before any await: on a phone the
  // IndexedDB read below can take long enough that a reader can't tell the
  // tap registered. (No permission re-check here: #edit-source is only
  // rendered when buildSourceHtml already decided canEdit, and the server
  // enforces ownership on the upsert regardless.)
  perfMark('source-edit-click');
  const editBtn = self.container.querySelector("#edit-source");
  editBtn?.classList.add("inverted");
  editBtn?.setAttribute("aria-pressed", "true");

  const shown = await self.showEditForm();
  if (!shown) {
    editBtn?.classList.remove("inverted");
    editBtn?.setAttribute("aria-pressed", "false");
    return;
  }
  perfMark('source-edit-form-shown');
  perfMeasure('source-edit-open', 'source-edit-click', 'source-edit-form-shown');
}

export async function showEditForm(self: any): Promise<boolean> {
  const db = await openDatabase();
  const record = await getRecord(db, "library", book);

  if (!record) {
    showSourcePanelToast("This book’s library card isn’t available on this device yet.");
    return false;
  }

  // Store the editing record so auto-save can access it later
  self.editingRecord = record;

  // Hide the main content and show the edit form
  const sourceContent = self.container.querySelector("#source-content");
  const editFormContainer = self.container.querySelector("#edit-form-container");

  if (sourceContent && editFormContainer) {
    sourceContent.style.display = "none";
    editFormContainer.style.display = "block";
    editFormContainer.classList.remove("hidden");

    // SET EDIT MODE FLAG
    self.isInEditMode = true;

    // Invert edit button to show it's active
    const editBtn = self.container.querySelector("#edit-source");
    if (editBtn) editBtn.classList.add("inverted");

    // Pre-fill the form with current data
    self.populateEditForm(record);

    // Expand container to accommodate form
    self.expandForEditForm();

    // CRITICAL FIX: Reapply container styles now that edit form is visible
    self.setupSourceContainerStyles();

    // Set up form event listeners
    self.setupEditFormListeners(record);
    return true;
  }
  return false;
}

export function populateEditForm(self: any, record: any) {
  // Basic fields
  const titleField = self.container.querySelector("#edit-title");
  const authorField = self.container.querySelector("#edit-author");
  const yearField = self.container.querySelector("#edit-year");
  const urlField = self.container.querySelector("#edit-url");
  const bibtexField = self.container.querySelector("#edit-bibtex");
  const volumeField = self.container.querySelector("#edit-volume");
  const issueField2 = self.container.querySelector("#edit-issue");
  const booktitleField = self.container.querySelector("#edit-booktitle");
  const chapterField = self.container.querySelector("#edit-chapter");
  const editorField = self.container.querySelector("#edit-editor");

  if (titleField) titleField.value = record.title || "";
  if (authorField) authorField.value = record.author || record.creator || "";
  if (yearField) yearField.value = record.year || "";
  if (urlField) urlField.value = record.url || "";
  if (bibtexField) {
    bibtexField.value = record.bibtex || "";
    // Auto-resize textarea to fit content
    bibtexField.style.height = "auto";
    bibtexField.style.height = bibtexField.scrollHeight + "px";
    bibtexField.addEventListener("input", () => {
      bibtexField.style.height = "auto";
      bibtexField.style.height = bibtexField.scrollHeight + "px";
    });
  }
  if (volumeField) volumeField.value = record.volume || "";
  if (issueField2) issueField2.value = record.issue || "";
  if (booktitleField) booktitleField.value = record.booktitle || "";
  if (chapterField) chapterField.value = record.chapter || "";
  if (editorField) editorField.value = record.editor || "";

  // Licence section (grouped vocabulary + custom licence books)
  populateLicenseFields(self.container, record);

  // Set the correct radio button for type
  const typeRadios = self.container.querySelectorAll('input[name="type"]');
  const recordType = record.type || "book";
  typeRadios.forEach((radio: any) => {
    radio.checked = radio.value === recordType;
  });

  // Show optional fields based on type
  self.showOptionalFieldsForType(recordType, record);
}

export function showOptionalFieldsForType(self: any, type: any, record: any = {}) {
  // Hide all optional fields first (like the original showFieldsForType)
  self.container.querySelectorAll('.optional-field').forEach((field: any) => {
    field.style.display = 'none';
    // Also hide the label (previous sibling)
    if (field.previousElementSibling && field.previousElementSibling.classList.contains('optional-field')) {
      field.previousElementSibling.style.display = 'none';
    }
  });

  // Show fields based on type (same logic as newBookForm.js)
  if (type === 'article') {
    const journal = self.container.querySelector('#edit-journal');
    const journalLabel = self.container.querySelector('label[for="edit-journal"]');
    const pages = self.container.querySelector('#edit-pages');
    const pagesLabel = self.container.querySelector('label[for="edit-pages"]');
    const volume = self.container.querySelector('#edit-volume');
    const volumeLabel = self.container.querySelector('label[for="edit-volume"]');
    const issue = self.container.querySelector('#edit-issue');
    const issueLabel = self.container.querySelector('label[for="edit-issue"]');

    if (journal && journalLabel) {
      journal.style.display = 'block';
      journalLabel.style.display = 'block';
      journal.value = record.journal || '';
    }
    if (volume && volumeLabel) {
      volume.style.display = 'block';
      volumeLabel.style.display = 'block';
      volume.value = record.volume || '';
    }
    if (issue && issueLabel) {
      issue.style.display = 'block';
      issueLabel.style.display = 'block';
      issue.value = record.issue || '';
    }
    if (pages && pagesLabel) {
      pages.style.display = 'block';
      pagesLabel.style.display = 'block';
      pages.value = record.pages || '';
    }
  } else if (type === 'book') {
    const publisher = self.container.querySelector('#edit-publisher');
    const publisherLabel = self.container.querySelector('label[for="edit-publisher"]');

    if (publisher && publisherLabel) {
      publisher.style.display = 'block';
      publisherLabel.style.display = 'block';
      publisher.value = record.publisher || '';
    }
  } else if (type === 'incollection') {
    const booktitle = self.container.querySelector('#edit-booktitle');
    const booktitleLabel = self.container.querySelector('label[for="edit-booktitle"]');
    const editor = self.container.querySelector('#edit-editor');
    const editorLabel = self.container.querySelector('label[for="edit-editor"]');
    const publisher = self.container.querySelector('#edit-publisher');
    const publisherLabel = self.container.querySelector('label[for="edit-publisher"]');
    const pages = self.container.querySelector('#edit-pages');
    const pagesLabel = self.container.querySelector('label[for="edit-pages"]');
    const chapter = self.container.querySelector('#edit-chapter');
    const chapterLabel = self.container.querySelector('label[for="edit-chapter"]');

    if (booktitle && booktitleLabel) {
      booktitle.style.display = 'block';
      booktitleLabel.style.display = 'block';
      booktitle.value = record.booktitle || '';
    }
    if (editor && editorLabel) {
      editor.style.display = 'block';
      editorLabel.style.display = 'block';
      editor.value = record.editor || '';
    }
    if (publisher && publisherLabel) {
      publisher.style.display = 'block';
      publisherLabel.style.display = 'block';
      publisher.value = record.publisher || '';
    }
    if (chapter && chapterLabel) {
      chapter.style.display = 'block';
      chapterLabel.style.display = 'block';
      chapter.value = record.chapter || '';
    }
    if (pages && pagesLabel) {
      pages.style.display = 'block';
      pagesLabel.style.display = 'block';
      pages.value = record.pages || '';
    }
  } else if (type === 'phdthesis') {
    const school = self.container.querySelector('#edit-school');
    const schoolLabel = self.container.querySelector('label[for="edit-school"]');

    if (school && schoolLabel) {
      school.style.display = 'block';
      schoolLabel.style.display = 'block';
      school.value = record.school || '';
    }
  } else if (type === 'misc') {
    const note = self.container.querySelector('#edit-note');
    const noteLabel = self.container.querySelector('label[for="edit-note"]');

    if (note && noteLabel) {
      note.style.display = 'block';
      noteLabel.style.display = 'block';
      note.value = record.note || '';
    }
  }
}

export function populateFieldsFromBibtex(self: any) {
  const bibtexField = self.container.querySelector('#edit-bibtex');
  if (!bibtexField) return;

  const bibtexText = bibtexField.value.trim();
  if (!bibtexText) return;

  // Same shared EXACT-key parser the cite form uses — see
  // AUTOFILL_FIELD_BY_BIBTEX_KEY in utilities/bibtexProcessor.ts for the four
  // ways the per-field regexes this replaced mis-filled a real publisher export.
  const values = bibtexAutofillValues(bibtexText);

  let changed = false;
  Object.entries(values).forEach(([field, value]) => {
    const element = self.container.querySelector(`#edit-${field}`);
    if (!element) return;

    let newVal = value;

    // Auto-format URL if it's a URL field
    if (field === 'url' && newVal && !newVal.match(/^https?:\/\//i)) {
      newVal = `https://${newVal}`;
    }

    if (element.value !== newVal) {
      element.value = newVal;
      changed = true;
    }
  });

  // If fields were updated programmatically, trigger their validation listeners
  if (changed) {
    const title = self.container.querySelector('#edit-title');
    if (title) title.dispatchEvent(new Event('input', { bubbles: true }));
  }
}

export function cleanUrl(self: any, url: any) {
  if (!url) return url;

  try {
    const urlObj = new URL(url);

    // Common tracking parameters to remove
    const trackingParams = [
      'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
      'fbclid', 'gclid', 'msclkid', 'mc_cid', 'mc_eid',
      '_ga', '_gl', 'ref', 'source', 'referrer'
    ];

    // Remove tracking parameters
    trackingParams.forEach(param => {
      urlObj.searchParams.delete(param);
    });

    return urlObj.toString();
  } catch (e) {
    // If URL is invalid, return as-is
    return url;
  }
}

export function validateUrl(self: any, value: any) {
  if (!value) return { valid: true, message: '' }; // Optional field

  // Auto-format URL if it doesn't have a protocol
  let formattedUrl = value.trim();
  if (formattedUrl && !formattedUrl.match(/^https?:\/\//i)) {
    formattedUrl = `https://${formattedUrl}`;
  }

  // Clean tracking parameters from URL
  formattedUrl = self.cleanUrl(formattedUrl);

  try {
    new URL(formattedUrl);
    return { valid: true, message: 'Valid URL', formattedValue: formattedUrl };
  } catch (e) {
    return { valid: false, message: 'Please enter a valid URL (e.g., example.com or https://example.com)' };
  }
}

export function expandForEditForm(self: any) {
  // Expand container for edit form (override CSS width temporarily)
  const vw = window.innerWidth;
  let w;
  if (vw <= 480) {
    w = vw - 16;                // phone: near full width
  } else if (vw <= 1024) {
    w = Math.min(vw - 40, 600); // tablet: up to 600px
  } else {
    w = 600;                    // desktop
  }
  const h = Math.min(window.innerHeight * 0.9, 700);

  self.container.style.width = `${w}px`;
  self.container.style.height = `${h}px`;
}

export function setupEditFormListeners(self: any, record: any) {
  const form = self.container.querySelector("#edit-source-form");
  const typeRadios = self.container.querySelectorAll('input[name="type"]');

  const bibtexField = self.container.querySelector("#edit-bibtex");
  const urlField = self.container.querySelector("#edit-url");
  wireLicenseFields(self.container, record);

  // Type change listeners for radio buttons
  typeRadios.forEach((radio: any) => {
    radio.addEventListener("change", (e: any) => {
      if (e.target.checked) {
        self.showOptionalFieldsForType(e.target.value, record);
      }
    });
  });


  // URL field auto-formatting
  if (urlField) {
    urlField.addEventListener('blur', () => {
      const result = self.validateUrl(urlField.value);

      // Auto-format the URL in the input field if validation succeeded
      if (result.valid && result.formattedValue && result.formattedValue !== urlField.value) {
        urlField.value = result.formattedValue;
      }
    });
  }

  // BibTeX field listeners (same as newBookForm.js)
  if (bibtexField) {
    // Helper to trigger validation after autofill
    const triggerAutoValidation = () => {
      const titleField = self.container.querySelector("#edit-title");
      if (titleField) titleField.dispatchEvent(new Event('input', { bubbles: true }));
    };

    bibtexField.addEventListener('paste', (e: any) => {
      setTimeout(() => {
        const bibtexText = bibtexField.value;
        const typeMatch = bibtexText.match(/@(\w+)\s*\{/i);

        if (typeMatch) {
          const bibType = typeMatch[1].toLowerCase();
          const radio = self.container.querySelector(`input[name="type"][value="${bibType}"]`);

          if (radio) {
            radio.checked = true;
            self.showOptionalFieldsForType(bibType, record);
          } else {
            const miscRadio = self.container.querySelector('input[name="type"][value="misc"]');
            if (miscRadio) {
              miscRadio.checked = true;
              self.showOptionalFieldsForType('misc', record);
            }
          }

          setTimeout(() => {
            self.populateFieldsFromBibtex();
            triggerAutoValidation();
          }, 50);
        }
      }, 0);
    });

    bibtexField.addEventListener('input', () => {
      clearTimeout(bibtexField.debounceTimer);
      bibtexField.debounceTimer = setTimeout(() => {
        const bibtexText = bibtexField.value;
        const typeMatch = bibtexText.match(/@(\w+)\s*\{/i);

        if (typeMatch) {
          const bibType = typeMatch[1].toLowerCase();
          const radio = self.container.querySelector(`input[name="type"][value="${bibType}"]`);

          if (radio) {
            radio.checked = true;
            self.showOptionalFieldsForType(bibType, record);
          }
        }

        // Always populate fields if there's any BibTeX-like content
        self.populateFieldsFromBibtex();
        triggerAutoValidation();
      }, 300);
    });

    // Drag-and-drop .bib file support
    bibtexField.addEventListener('dragover', (e: any) => {
      e.preventDefault();
      bibtexField.style.borderColor = 'var(--hyperlit-orange)';
    });

    bibtexField.addEventListener('dragleave', () => {
      bibtexField.style.borderColor = '';
    });

    bibtexField.addEventListener('drop', (e: any) => {
      e.preventDefault();
      bibtexField.style.borderColor = '';
      const file = e.dataTransfer.files[0];
      if (file && (file.name.endsWith('.bib') || file.type === 'text/plain' || file.type === 'application/x-bibtex')) {
        const reader = new FileReader();
        reader.onload = () => {
          bibtexField.value = (reader.result as string).trim();
          // Auto-resize
          bibtexField.style.height = 'auto';
          bibtexField.style.height = bibtexField.scrollHeight + 'px';
          // Trigger the same paste-like flow
          const bibtexText = bibtexField.value;
          const typeMatch = bibtexText.match(/@(\w+)\s*\{/i);
          if (typeMatch) {
            const bibType = typeMatch[1].toLowerCase();
            const radio = self.container.querySelector(`input[name="type"][value="${bibType}"]`);
            if (radio) {
              radio.checked = true;
              self.showOptionalFieldsForType(bibType, record);
            } else {
              const miscRadio = self.container.querySelector('input[name="type"][value="misc"]');
              if (miscRadio) {
                miscRadio.checked = true;
                self.showOptionalFieldsForType('misc', record);
              }
            }
          }
          self.populateFieldsFromBibtex();
          triggerAutoValidation();
        };
        reader.readAsText(file);
      }
    });
  }


  // Form submission
  if (form) {
    form.addEventListener("submit", async (e: any) => {
      e.preventDefault();
      await self.handleFormSubmit(record);
    });
  }
}

/**
 * Build the record a save would write, from the form AS IT IS NOW. Synchronous
 * on purpose: commitEditForm hides the form straight after, so the values must
 * be read first.
 */
function snapshotEditForm(self: any): { base: LibraryRecord; formData: any } | null {
  if (!self.isInEditMode || !self.editingRecord) return null;
  const formData = self.collectFormData();
  formData.book = self.editingRecord.book;
  return { base: self.editingRecord, formData };
}

/** Mark the edit button as saving (aria-busy) / done. */
function setSaving(self: any, saving: boolean) {
  const editBtn = self.container?.querySelector("#edit-source");
  if (!editBtn) return;
  editBtn.classList.toggle("is-saving", saving);
  if (saving) {
    editBtn.setAttribute("aria-busy", "true");
    editBtn.setAttribute("title", "Saving the library card…");
  } else {
    editBtn.removeAttribute("aria-busy");
    editBtn.setAttribute("title", "Edit library card");
  }
}

/**
 * Save the library card and close the form WITHOUT making the reader wait.
 *
 *   1. read the form (synchronously) and hide it — the press is answered now;
 *   2. write IndexedDB and show the new citation from it (local, fast);
 *   3. upsert to the server; adopt its licence verdict and refresh the card
 *      again if the server changed anything;
 *   4. a failure is a toast, never alert(): the local copy keeps the edit.
 *
 * Nothing else in the panel is rebuilt or re-fetched (see refreshCitationDisplay).
 * Resolves when the server has answered (or refused) — callers that close the
 * panel don't await it.
 */
export async function commitEditForm(self: any): Promise<boolean> {
  const snap = snapshotEditForm(self);
  if (!snap) return false;
  perfMark('source-save-start');
  self.hideEditForm();
  setSaving(self, true);
  self._pendingSave = (async () => {
    try {
      const finalBibtex = await generateBibtexFromForm(snap.formData);
      const updatedRecord: LibraryRecord = {
        ...snap.base,
        ...snap.formData,
        bibtex: finalBibtex,
        timestamp: Date.now(),
        book: snap.base.book, // primary key never changes
      };
      // 🧹 Clean the record before saving to prevent payload bloat
      const cleanedRecord = prepareLibraryForIndexedDB(updatedRecord);
      const db = await openDatabase();
      const tx = db.transaction("library", "readwrite");
      await tx.objectStore("library").put(cleanedRecord);
      // A human has chosen this title — stop the first-node sync tracking the
      // heading, or the next edit to node 100 would overwrite it.
      forgetAutoDerivedTitle(cleanedRecord.book);
      await self.refreshCitationDisplay();

      try {
        await self.syncLibraryRecordToBackend(cleanedRecord);
        // The server may have decided the licence columns — show its verdict.
        await self.refreshCitationDisplay();
        verbose.content('library card saved', '/components/sourceContainer/editForm');
        return true;
      } catch (syncError) {
        log.error('library card did not reach the server', '/components/sourceContainer/editForm', syncError);
        showSourcePanelToast('Couldn’t save the library card to the server. Your change is kept on this device — edit and save again to retry.', 7000);
        return false;
      }
    } catch (error) {
      log.error('library card save failed', '/components/sourceContainer/editForm', error);
      showSourcePanelToast('Couldn’t save the library card.', 7000);
      return false;
    } finally {
      setSaving(self, false);
      perfMark('source-save-done');
      perfMeasure('source-save', 'source-save-start', 'source-save-done');
    }
  })();
  return self._pendingSave;
}

/** Kept for callers that want to wait for the whole save (it no longer blocks the UI). */
export async function saveEditForm(self: any) {
  return self.commitEditForm();
}

export function hideEditForm(self: any) {
  // CLEAR EDIT MODE FLAG
  self.isInEditMode = false;
  self.editingRecord = null;

  const sourceContent = self.container.querySelector("#source-content");
  const editFormContainer = self.container.querySelector("#edit-form-container");

  if (sourceContent && editFormContainer) {
    sourceContent.style.display = "block";
    editFormContainer.style.display = "none";
    editFormContainer.classList.add("hidden");

    // Remove inverted state from edit button
    const editBtn = self.container.querySelector("#edit-source");
    if (editBtn) {
      editBtn.classList.remove("inverted");
      editBtn.setAttribute("aria-pressed", "false");
    }

    // Reset to CSS dimensions by removing inline width/height
    self.container.style.width = "";
    self.container.style.height = "";

    // Clean up any stale inline styles on source-content from previous bug
    const sourceScroller = self.container.querySelector('#source-content');
    if (sourceScroller) {
      sourceScroller.style.paddingLeft = '';
      sourceScroller.style.paddingRight = '';
    }
    // No re-wiring needed: the panel's DOM was hidden, not replaced, so every
    // listener on it is still attached (and re-running the full attach used to
    // re-fire every status fetch on each save).
  }
}

/** The form's own Save button: same commit as the edit-button toggle. */
export async function handleFormSubmit(self: any, _originalRecord: any) {
  await self.commitEditForm();
}

export async function syncLibraryRecordToBackend(self: any, libraryRecord: LibraryRecord) {
  const csrfToken = (document.querySelector('meta[name="csrf-token"]') as any)?.content;

  // 🧹 Clean the library record and prepare raw_json for PostgreSQL
  const cleanedForSync = {
    ...libraryRecord,
    raw_json: JSON.stringify(cleanLibraryItemForStorage(libraryRecord))
  };

  const response = await fetch('/api/db/library/upsert', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-CSRF-TOKEN': csrfToken,
    },
    credentials: 'include',
    body: JSON.stringify({
      data: cleanedForSync // The upsert endpoint expects a single record in the data field

    })
  });

  if (!response.ok) {
    const errorText = await response.text();
    throw new Error(`Backend sync failed: ${response.status} - ${errorText}`);
  }

  const result = await response.json();

  // A library save bumps the book's server `timestamp`; catch our frozen `base_timestamp` up to
  // the server's CONFIRMED value (result.library.timestamp) so the next node edit doesn't
  // false-409. Shared with the AI-review path; the unified node sync does its own advance.
  await advanceBaseTimestamp(libraryRecord.book, result?.library?.timestamp ?? libraryRecord.timestamp);

  // The server decides the licence columns (it ignores a blank code, validates the licence
  // book and stamps license_book_at) — adopt its verdict locally so the reader shows it.
  if (result?.library) {
    await adoptServerLicense(libraryRecord.book, result.library);
  }

  return result;
}

export function collectFormData(self: any) {
  const form = self.container.querySelector("#edit-source-form");
  const formData = new FormData(form);
  const data: any = {};

  for (const [key, value] of formData.entries()) {
    data[key] = value;
  }

  // Make sure we get the selected radio button type
  const checkedTypeRadio = self.container.querySelector('input[name="type"]:checked');
  if (checkedTypeRadio) {
    data.type = checkedTypeRadio.value;
  }


  // Collect all fields including BibTeX
  const allFields = ["title", "author", "year", "url", "bibtex", "journal", "pages", "publisher", "school", "note", "volume", "issue", "booktitle", "chapter", "editor"];
  allFields.forEach(fieldName => {
    const field = self.container.querySelector(`#edit-${fieldName.replaceAll('_', '-')}`);
    if (field) {
      data[fieldName] = field.value || '';
    }
  });

  // Licence fields have their own collector: it must not send license_book before the list
  // has loaded, nor the inner controls' raw values.
  Object.assign(data, collectLicenseFields(self.container));

  return data;
}

/**
 * Re-render ONLY what the library card drives — the citation line (with its
 * wand), the licence line, the completeness line and the source-status block —
 * swapped in place from a fresh build. The rest of the panel (download
 * buttons mid-state, the Tools drawer, likes, the versions rail, polls in
 * flight) is left alone: re-injecting the whole panel used to tear all of it
 * down and re-request every status endpoint on every save.
 */
export async function refreshCitationDisplay(self: any) {
  const html = await buildSourceHtml(book);
  const live: HTMLElement | null = self.container?.querySelector('#source-content');
  if (!live) return;
  const fresh = document.createElement('template');
  fresh.innerHTML = html;
  const next = fresh.content.querySelector('#source-content');
  if (!next) return;

  const swap = (sel: string, mode: 'outer' | 'inner' = 'outer') => {
    const a = live.querySelector(sel);
    const b = next.querySelector(sel);
    if (a && b) {
      if (mode === 'inner') a.innerHTML = b.innerHTML;
      else a.replaceWith(b);
    } else if (a && !b) {
      a.remove();
    }
    return { a, b };
  };

  swap('.citation');
  // The licence line may be absent before and present after (or vice versa).
  const lic = swap('.license-line');
  if (!lic.a && lic.b) (live.querySelector('.citation-translation-note') ?? live.querySelector('.citation'))?.after(lic.b);
  const comp = swap('.completeness-line');
  if (!comp.a && comp.b) (live.querySelector('.license-line') ?? live.querySelector('.citation'))?.after(comp.b);
  // The wand's proposal card (applying it is one of the callers): the fresh
  // build's mount is empty, so this clears an applied card; and the mount
  // comes and goes with the wand itself.
  const mount = swap('#auto-meta-mount');
  if (!mount.a && mount.b) live.querySelector('.completeness-line, .license-line, .citation')?.after(mount.b);
  // Delegated listeners live on the section element itself — replace its
  // contents, never the element.
  swap('#check-source-section', 'inner');

  // New wand button inside the citation line → wire it (idempotent, fetch-free).
  self.wireListeners();
}

const SERVER_LICENSE_FIELDS = ['license', 'custom_license_text', 'license_url', 'license_book', 'license_book_at'] as const;

async function adoptServerLicense(bookId: string, serverLibrary: Record<string, unknown>) {
  try {
    const db = await openDatabase();
    const tx = db.transaction('library', 'readwrite');
    const store = tx.objectStore('library');
    const current = await new Promise<LibraryRecord | undefined>((resolve, reject) => {
      const req = store.get(bookId);
      req.onsuccess = () => resolve(req.result as LibraryRecord | undefined);
      req.onerror = () => reject(req.error);
    });
    if (!current) return;
    const next: Record<string, unknown> = { ...current };
    let changed = false;
    for (const f of SERVER_LICENSE_FIELDS) {
      if (f in serverLibrary && next[f] !== serverLibrary[f]) {
        next[f] = serverLibrary[f];
        changed = true;
      }
    }
    if (changed) store.put(next);
  } catch (e) {
    log.error('could not adopt server licence fields', '/components/sourceContainer/editForm', e);
  }
}
