import { getCurrentUserId } from "./auth/index";
import { log, verbose } from "./logger";
import { authorsToBibtexField, formatAuthorsForReference } from "./authorList";

/**
 * Parse the `key = {value}` / `key = "value"` fields out of a BibTeX entry.
 * Brace-aware to ONE nesting level, so protected names survive intact:
 * `author = {{van Rossum}, Guido and {World Health Organization}}` parses whole,
 * where the old first-closing-brace regex truncated at `{van Rossum}`.
 * Keys are lowercased. Values keep their inner braces (splitAuthors strips them).
 *
 * A bare unquoted value (`year = 2026,` — legal BibTeX, and what several
 * exporters emit for year/volume) is read too: it was silently DROPPED before,
 * which mattered once the form autofill below started reading its fields from
 * here instead of its own per-field regexes.
 */
export function parseBibtexFields(bibtex: string): Record<string, string> {
  const fields: Record<string, string> = {};
  // Braced/quoted alternatives come FIRST — the bare branch must only ever pick
  // up a value that has no delimiter of its own.
  const fieldRegex = /(\w+)\s*=\s*(?:\{((?:[^{}]|\{[^{}]*\})*)\}|"([^"]*)"|([^,{}"\s][^,{}"]*))/g;
  let match: RegExpExecArray | null;
  while ((match = fieldRegex.exec(String(bibtex ?? ''))) !== null) {
    fields[match[1]!.toLowerCase()] = (match[2] ?? match[3] ?? match[4] ?? '').trim();
  }
  return fields;
}

/**
 * BibTeX key → cite-form field id, for autofilling a pasted entry into the
 * new-book form and the source panel's pencil form.
 *
 * EXACT KEYS, and that is the whole point. Both forms used to carry their own
 * block of per-field regexes (`/note\s*=\s*[{"]([^}"]+)[}"]/i` and friends),
 * which were unanchored and delimiter-naive, so a real OJS export
 * (`~/Downloads/bibtex.bib`, the Weizenbaum article — kept as the fixture in
 * tests/javascript/utilities/bibtexAutofill.test.js) mis-filled four ways at once:
 *
 *  - `abstractNote={…}` matched the `note` pattern on its TAIL, so a 1210-char
 *    abstract landed in the Note field → into `library.bibtex` as `note = {…}` →
 *    appended verbatim to the citation on every server-rendered library card
 *    (LibraryCardGenerator::generateHtmlCitation renders `note` last). Home,
 *    user page, shelves, journal feeds.
 *  - `booktitle`/`bookauthor` matched `title`/`author` the same way, so an
 *    @incollection export whose booktitle came first autofilled the anthology's
 *    title as the chapter's.
 *  - any ASCII apostrophe ended the value: `title={Marx's Capital}` → `Marx`.
 *  - `DOI={…}` had no pattern at all and was dropped.
 *
 * Unrecognised keys are IGNORED rather than guessed at. `abstractNote`/`abstract`
 * and `doi` are deliberately absent: neither form has an input for them and
 * neither `POST /import-file` nor the library upsert accepts one, so there is
 * nowhere honest to put them yet — dropping an abstract beats filing it as a
 * citation field. Wiring `library.abstract` (it feeds the book page's meta
 * description + JSON-LD) through import is its own change.
 */
const AUTOFILL_FIELD_BY_BIBTEX_KEY: Readonly<Record<string, string>> = {
  title: 'title',
  author: 'author',
  journal: 'journal',
  year: 'year',
  pages: 'pages',
  publisher: 'publisher',
  school: 'school',
  note: 'note',
  url: 'url',
  volume: 'volume',
  number: 'issue',
  booktitle: 'booktitle',
  chapter: 'chapter',
  editor: 'editor',
};

/**
 * The form-field values a pasted BibTeX entry implies: `{ title, author, … }`,
 * keyed by FORM field name (so `number` arrives as `issue`). Keys the entry
 * doesn't carry are absent rather than empty — callers only ever assign what is
 * present, so a paste never blanks a field the user typed themselves.
 */
export function bibtexAutofillValues(bibtex: string): Record<string, string> {
  const fields = parseBibtexFields(bibtex);
  const out: Record<string, string> = {};

  for (const [key, formField] of Object.entries(AUTOFILL_FIELD_BY_BIBTEX_KEY)) {
    const value = fields[key];
    if (value === undefined || value === '') continue;
    out[formField] = value;
  }

  // A year field can legitimately read `2026`, `Sep. 2026` or `{2026}a`; the
  // forms bind it to <input type="number">, so take the 4-digit year out of it
  // (the per-field regex this replaces captured `(\d+)` for the same reason).
  if (out.year) {
    const year = out.year.match(/\d{4}/);
    if (year) out.year = year[0];
    else delete out.year;
  }

  return out;
}

/** The `@type{key,` citation key of an entry — the cite form offers it as the book id. */
export function bibtexEntryKey(bibtex: string): string | null {
  const match = String(bibtex ?? '').match(/@\w+\s*\{\s*([^,\s]+)\s*,/);
  return match ? match[1]!.trim() : null;
}

const CITATION_ARTICLE_TYPES = new Set(['article', 'journal-article', 'journal article', 'proceedings-article', 'conference-paper', 'paper']);
const CITATION_CHAPTER_TYPES = new Set(['incollection', 'book-chapter', 'chapter', 'book chapter']);

/**
 * A DOI as a resolvable link. Accepts a bare DOI (`10.1332/knjy6381`), a `doi:` prefixed one, or an
 * already-resolved doi.org URL, and returns `https://doi.org/<doi>` — null for anything that isn't a
 * DOI. The persistent identifier is the citation link of record: publisher deep links (especially the
 * `/downloadpdf/` URLs OpenAlex reports as `oa_url`) rot or 403 when clicked, the DOI never does.
 */
export function doiToUrl(doi: any): string | null {
  const raw = String(doi ?? '').trim().replace(/^doi:\s*/i, '').replace(/^https?:\/\/(?:dx\.)?doi\.org\//i, '');
  return /^10\.\d{4,9}\/\S+$/.test(raw) ? `https://doi.org/${raw}` : null;
}

/**
 * Format a citation from plain metadata (title/author/year/journal/publisher/doi/type + optional
 * volume/issue/pages/booktitle/chapter/editor/url). The shared core behind formatBibtexToCitation,
 * and used directly to render a canonical_source's citation (from /best-version metadata) — e.g. the
 * clean "Verified by author" reference and the "could this be…" candidate lines in the citation card.
 * Pure + synchronous. `type` accepts BibTeX entry types (article/incollection/book) OR external ones
 * (journal-article/book-chapter). Author must already be resolved (no anonymisation here).
 */
export function formatMetadataToCitation(meta: any): string {
  // Full author lists are stored; the reference-list et-al cutoff is applied
  // here at render time ("Anon"/"Anon (me)"/UUIDs pass through untouched).
  const author = formatAuthorsForReference(String(meta?.author || 'Unknown Author'));
  const title = meta?.title || 'Untitled';
  const journal = meta?.journal || null;
  // A linked publisher (`publisher_url`): a saved search book's scope
  // ("Archive: …" → /a/…). Same link rules as the title's url below.
  const publisherUrl = meta?.publisher_url || null;
  const safePublisherUrl = publisherUrl && (/^\/(?!\/)/.test(publisherUrl) || /^https?:\/\//i.test(publisherUrl)) ? publisherUrl : null;
  const publisher = meta?.publisher
    ? (safePublisherUrl
      ? `<a href="${safePublisherUrl.replace(/"/g, '&quot;')}"${/^\//.test(safePublisherUrl) ? '' : ' target="_blank"'}>${meta.publisher}</a>`
      : meta.publisher)
    : null;
  const year = meta?.year ?? null;
  const pages = meta?.pages || null;
  // An explicit `url` wins (a caller that picked one — e.g. the hypercite card preferring the
  // readable full text — means it); otherwise the DOI is the link. Never leave a bare DOI here:
  // it isn't http(s), so it would silently render as an unlinked title.
  const url = meta?.url || doiToUrl(meta?.doi) || null;
  const volume = meta?.volume || null;
  const issue = meta?.issue || meta?.number || null;
  const booktitle = meta?.booktitle || null;
  const editor = meta?.editor || null;

  const entryType = String(meta?.type || 'misc').toLowerCase();
  const isArticle = CITATION_ARTICLE_TYPES.has(entryType);
  const isChapter = CITATION_CHAPTER_TYPES.has(entryType);

  // Title formatting: quotes for articles/chapters, italics for books.
  let formattedTitle = (isArticle || isChapter) ? `"${title}"` : `<i>${title}</i>`;
  // A root-relative path ("/book_123", never "//host") is an in-app Hyperlit link: same tab, so the
  // SPA handles it. Rejecting it here left a reference we HOLD a version of with no link at all.
  const isInternal = !!url && /^\/(?!\/)/.test(url);
  const safeUrl = url && (isInternal || /^https?:\/\//i.test(url)) ? url : null;
  if (safeUrl) {
    formattedTitle = isInternal
      ? `<a href="${safeUrl}">${formattedTitle}</a>`
      : `<a href="${safeUrl}" target="_blank">${formattedTitle}</a>`;
  }

  let citation = `${author}, ${formattedTitle}`;

  if (isChapter) {
    citation += ` in <i>${booktitle}</i>`;
    if (volume) {
      citation += `, vol. ${volume}`;
      if (issue) citation += `(${issue})`;
    }
    const parenthetical = [];
    if (editor) parenthetical.push(`ed. ${editor}`);
    if (publisher) parenthetical.push(publisher);
    if (year) parenthetical.push(year);
    if (parenthetical.length > 0) citation += ` (${parenthetical.join(', ')})`;
    if (pages) citation += `, ${pages}`;
  } else if (isArticle) {
    if (journal) citation += `, ${journal}`;
    if (volume) {
      citation += `, ${volume}`;
      if (issue) citation += `(${issue})`;
    }
    if (year) citation += ` (${year})`;
    if (pages) citation += `, ${pages}`;
  } else {
    if (publisher) {
      citation += ` (${publisher}`;
      if (year) citation += `, ${year}`;
      citation += `)`;
    } else if (year) {
      citation += ` (${year})`;
    }
    if (pages) citation += `, ${pages}`;
  }

  citation += ".";
  return citation;
}

/**
 * Converts a BibTeX entry into a formatted academic citation.
 * @param {string} bibtex - The BibTeX string.
 * @returns {Promise<string>} - The formatted citation.
 */
export async function formatBibtexToCitation(bibtex: any, preResolvedUserId = null) {
  // Brace-aware shared parser (keys lowercased) — the old local regex truncated
  // values at the first inner brace, corrupting protected author names.
  const fields = parseBibtexFields(String(bibtex ?? ''));
  const rawAuthor = fields.author || "";
  const currentUserId = preResolvedUserId || await getCurrentUserId();

  // Decide what to show for author
  let author: any;
  if (rawAuthor === currentUserId && /^[0-9a-fA-F-]{36}$/.test(rawAuthor)) {
    // Anonymous user viewing their own work
    author = "Anon (me)";
  } else if (/^[0-9a-fA-F-]{36}$/.test(rawAuthor)) {
    // Someone else's anonymous work
    author = "Anon";
  } else {
    // Real username or unknown
    author = rawAuthor || "Unknown Author";
  }

  // Parse the declared entry type from the BibTeX string (e.g. @article, @incollection)
  const typeMatch = bibtex.match(/@(\w+)\s*\{/);
  const entryType = typeMatch ? typeMatch[1].toLowerCase() : 'misc';

  // Delegate the actual formatting to the shared metadata formatter (author already resolved above;
  // BibTeX uses "number" for issue, and keeps the "Unknown Year" fallback for missing years).
  return formatMetadataToCitation({
    author,
    title: fields.title || "Untitled",
    journal: fields.journal || null,
    publisher: fields.publisher || null,
    publisher_url: fields.publisher_url || null,
    year: fields.year || "Unknown Year",
    pages: fields.pages || null,
    url: fields.url || null,
    doi: fields.doi || null,
    volume: fields.volume || null,
    issue: fields.number || null,
    booktitle: fields.booktitle || null,
    editor: fields.editor || null,
    type: entryType,
  });
}



export function generateBibtexFromForm(data: any) {
  // Use the book ID as the citation key (book is the primary key)
  const citationID = data.book && data.book.trim() !== ''
    ? data.book.trim()
    : 'citation' + Date.now();

  // Use the type or default to misc
  const type = data.type || 'misc';

  // Helper to escape special characters in BibTeX fields
  function escapeBibtex(value: any) {
    if (!value) return '';
    return value.replace(/[{}]/g, '\\$&'); // escape braces
  }

  // Define which fields are relevant for each BibTeX type
  const typeFields = {
    article:       ['author', 'title', 'journal', 'year', 'volume', 'issue', 'pages', 'url', 'note'],
    book:          ['author', 'title', 'publisher', 'year', 'pages', 'url', 'note'],
    incollection:  ['author', 'title', 'booktitle', 'editor', 'publisher', 'year', 'chapter', 'volume', 'issue', 'pages', 'url', 'note'],
    phdthesis:     ['author', 'title', 'school', 'year', 'url', 'note'],
    misc:          ['author', 'title', 'year', 'url', 'note'],
  };
  const allowedFields = (typeFields as any)[type] || typeFields.misc;

  // Map from form field names to BibTeX field names
  const bibtexFieldName = (field: any) => field === 'issue' ? 'number' : field;

  // Build the BibTeX entry lines — only include fields relevant to the type
  let bibtexLines = [`@${type}{${citationID},`];

  for (const field of allowedFields) {
    if (data[field]) {
      bibtexLines.push(`  ${bibtexFieldName(field)} = {${escapeBibtex(data[field])}},`);
    }
  }

  // Remove trailing comma from last field
  if (bibtexLines.length > 1) {
    const lastIndex = bibtexLines.length - 1;
    bibtexLines[lastIndex] = bibtexLines[lastIndex]!.replace(/,$/, '');
  }

  bibtexLines.push('}');
  const generatedBibtex = bibtexLines.join('\n');
  return generatedBibtex;
}

export function buildBibtexEntry({ book, title, author, year }: any) {
  // Use book ID as citation key (book is the primary key)
  // Here we store the *raw* author ID field in the bibtex.
  //
  // The year comes from the RECORD and is omitted when it has none. This used
  // to stamp `new Date().getFullYear()` unconditionally, which is not a
  // fallback but a fabrication: every consumer formats this field as the
  // work's publication date, so an article imported in 2026 rendered as
  // "(2026)" in its hypercite panel while the citing book's bibliography —
  // reading canonical_source — correctly said (2024). formatBibtexToCitation
  // already degrades a missing year to "Unknown Year", which is honest.
  // The author is omitted when absent, like the year — interpolating a null
  // here stored the literal string "null" as the author, which then rendered
  // as "<strong>null</strong>" on every library card built from this entry.
  const lines = [`@book{${book},`];
  if (author !== undefined && author !== null && String(author).trim() !== '') {
    // Flat strings are "; "-joined; the BibTeX author field uses " and ".
    // UUIDs (anonymous creators) pass through authorsToBibtexField untouched.
    lines.push(`  author = {${authorsToBibtexField(String(author))}},`);
  }
  lines.push(`  title  = {${title}},`);
  const cleanYear = year === undefined || year === null ? '' : String(year).trim();
  if (cleanYear !== '') {
    lines.push(`  year   = {${cleanYear}},`);
  }
  lines.push('}');

  return lines.join('\n');
}

/**
 * Build a shareable citation for a book: human-readable HTML + plain text,
 * with the Hyperlit URL embedded and appended.
 * Tries IndexedDB first, falls back to server API, then builds a minimal entry.
 * Has no clipboard side effects — call this ahead of time and pass the result
 * to copyCitationToClipboard from inside a synchronous user-gesture handler.
 * @param {string} bookId - The book identifier
 * @returns {Promise<{html: string, text: string, url: string, bibtex: string}>}
 */
export async function prepareCitationShare(bookId: any) {
  const url = window.location.origin + '/' + bookId;
  let record: any = null;

  try {
    const { getLibraryObjectFromIndexedDB } = await import('../indexedDB/core/library');
    record = await getLibraryObjectFromIndexedDB(bookId);
  } catch (_) {}

  if (!record) {
    try {
      const { getLibraryRecordFromServer } = await import('../indexedDB/core/library');
      record = await getLibraryRecordFromServer(bookId);
    } catch (_) {}
  }

  let bibtex: any;
  if (record?.bibtex) {
    bibtex = record.bibtex.replace(/\}\s*$/, `  url    = {${url}}\n}`);
  } else {
    const author = record?.author || 'Unknown';
    const title = record?.title || bookId;
    const year = record?.year || '';
    const type = record?.type || 'misc';

    let fields = `  author = {${author}},\n  title  = {${title}},\n`;
    if (year) fields += `  year   = {${year}},\n`;
    if (record?.publisher) fields += `  publisher = {${record.publisher}},\n`;
    if (record?.journal) fields += `  journal = {${record.journal}},\n`;
    fields += `  url    = {${url}}\n`;

    bibtex = `@${type}{${bookId},\n${fields}}`;
  }

  const citationHtml = await formatBibtexToCitation(bibtex);

  const tmp = document.createElement('div');
  tmp.innerHTML = citationHtml;
  const citationText = (tmp.textContent || tmp.innerText || '').trim();

  const html = `${citationHtml}<br><a href="${url}">${url}</a>`;
  const text = `${citationText}\n${url}`;

  return { html, text, url, bibtex };
}

/**
 * Synchronously copy a prepared citation to the clipboard.
 * Multi-method to survive the strictest user-activation rules (Safari):
 *   1) contentEditable div + execCommand('copy') — preserves HTML formatting
 *   2) navigator.clipboard.write([ClipboardItem(...)]) — fire-and-forget
 *   3) textarea + execCommand('copy') — plain-text fallback
 * Pattern mirrors resources/js/hypercites/copy.js.
 * Must be called from inside a user gesture (no awaits between click and call).
 * @param {{html: string, text: string}} payload
 * @returns {boolean} true if at least one method reported success
 */
export function copyCitationToClipboard({ html, text }: any) {
  const sel: any = window.getSelection();
  const savedRange = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;

  let success = false;

  try {
    const tempDiv = document.createElement('div');
    tempDiv.contentEditable = 'true';
    tempDiv.innerHTML = html;
    tempDiv.style.cssText = 'position:absolute;left:-9999px;top:0;opacity:0;pointer-events:none;';
    document.body.appendChild(tempDiv);
    tempDiv.focus();

    const range = document.createRange();
    range.selectNodeContents(tempDiv);
    sel.removeAllRanges();
    sel.addRange(range);

    success = document.execCommand('copy');
    document.body.removeChild(tempDiv);
  } catch (err) {
    verbose.content('contentEditable copy failed, trying fallback', '/utilities/bibtexProcessor.ts', err);
  }

  if (!success && navigator.clipboard && window.ClipboardItem) {
    try {
      const item = new ClipboardItem({
        'text/html': new Blob([html], { type: 'text/html' }),
        'text/plain': new Blob([text], { type: 'text/plain' }),
      });
      navigator.clipboard.write([item]).catch(err => log.error('Modern clipboard write failed', '/utilities/bibtexProcessor.ts', err));
      success = true;
    } catch (err) {
      verbose.content('ClipboardItem setup failed, trying fallback', '/utilities/bibtexProcessor.ts', err);
    }
  }

  if (!success) {
    try {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.cssText = 'position:absolute;left:-9999px;top:0;';
      document.body.appendChild(ta);
      ta.focus();
      ta.select();
      success = document.execCommand('copy');
      document.body.removeChild(ta);
    } catch (err) {
      log.error('Plain-text fallback failed', '/utilities/bibtexProcessor.ts', err);
    }
  }

  if (savedRange) {
    sel.removeAllRanges();
    sel.addRange(savedRange);
  }

  return success;
}
