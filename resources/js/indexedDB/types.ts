/**
 * Shared types for the IndexedDB layer — the single source of truth for what
 * flows DOM → IndexedDB → Postgres (and back, via hydration).
 *
 * These shapes are PINNED by tests/javascript/indexedDB/*.characterization.test.js:
 *   - store/index layout ............ schema.characterization.test.js
 *   - record shapes on write ........ batchUpdate.characterization.test.js
 *   - the unified-sync contract ..... masterSync.characterization.test.js
 *   - rebuilt view shapes ........... rebuild.characterization.test.js
 *
 * When a type here changes, a characterization test should be changing in the
 * same commit — if it isn't, the type is drifting from reality.
 *
 * Fields marked `unknown`/optional with a TODO are not yet characterized;
 * tighten them as their modules get pinned and converted.
 */

/**
 * A book's identity: `"latest"`, `"most-recent"`, a numeric main-book id, or a sub-book id
 * like `book_<parent>/Fn<id>`. Branded so a bare string / LineId / DataNodeId can't be used
 * as a BookId — brand a raw string with asBookId() at DOM/URL/JSON boundaries.
 *
 * No fixed format to validate, so asBookId is a pure brand (like asDataNodeId).
 */
export type BookId = string & { readonly __brand: 'BookId' };

/** Brand a raw string as a BookId (pure — book ids have no validatable format). */
export function asBookId(s: string): BookId {
  return s as BookId;
}

/** Type guard: a non-empty string usable as a BookId. */
export function isBookId(s: string | null | undefined): s is BookId {
  return typeof s === 'string' && s.length > 0;
}

/** The "no specific book yet" fallback sentinel. */
export const LATEST: BookId = asBookId('latest');
/** Home-page synthetic book ids. */
export const MOST_RECENT: BookId = asBookId('most-recent');
export const MOST_CONNECTED: BookId = asBookId('most-connected');
export const MOST_LIT: BookId = asBookId('most-lit');

/**
 * A content chunk's id — the `.chunk[data-chunk-id]` group that batches ~100 nodes for
 * lazy loading. Canonical form is the NUMBER in NodeRecord.chunk_id (decimal-capable via
 * fractional indexing when a chunk is split — parseFloat, never parseInt). The DOM
 * `data-chunk-id` attribute is its string serialization.
 *
 * Branded so it is NOT interchangeable with startLine or any other number — `number`
 * alone can't tell a chunk_id from a startLine (the bug the deleted updateNodeHighlight had).
 * Branded numbers still support arithmetic/comparison (the result is plain number), so
 * `a.chunk_id - b.chunk_id` sorts keep working; the brand bites at assignments/param-passing.
 */
export type ChunkId = number & { readonly __brand: 'ChunkId' };

/** Brand a raw number as a ChunkId (pure). */
export function asChunkId(n: number): ChunkId {
  return n as ChunkId;
}

/** Type guard: a finite number usable as a ChunkId. */
export function isChunkId(n: unknown): n is ChunkId {
  return typeof n === 'number' && Number.isFinite(n);
}

/** Parse a DOM `data-chunk-id` string into a ChunkId — parseFloat (preserves decimals,
 *  NEVER parseInt: chunk ids can be decimals from fractional indexing). */
export function parseChunkId(attr: string): ChunkId {
  return asChunkId(parseFloat(attr));
}

export const DB_NAME = 'MarkdownDB';

/** Object stores in MarkdownDB (see core/connection.js ALL_STORE_CONFIGS). */
export const STORE_NAMES = [
  'nodes',
  'footnotes',
  'bibliography',
  'markdownStore',
  'hyperlights',
  'hypercites',
  'library',
  'historyLog',
] as const;
export type StoreName = (typeof STORE_NAMES)[number];

// ── Shared fragments ────────────────────────────────────────────────

export interface CharRange {
  charStart: number;
  charEnd: number;
}

/**
 * Hypercite relationship state machine (pinned in hypercites.test.js):
 * 0 citations → 'single', 1 → 'couple', ≥2 → 'poly'; 'ghost' = tombstone.
 * The `(string & {})` keeps legacy/unknown DB values assignable without
 * losing autocomplete on the known states.
 */
export type RelationshipStatus = 'single' | 'couple' | 'poly' | 'ghost' | (string & {});

/**
 * Footnote reference as carried on a node: extraction from the live DOM
 * produces `{id, marker}` objects (markers may be non-numeric: *, 23a…);
 * hydration-from-content produces bare id strings. Both occur in stored data.
 */
export type FootnoteRef = string | { id: string; marker: string };

export interface CitationRef {
  referenceId: string;
  text: string;
}

// ── nodes store ─────────────────────────────────────────────────────

/**
 * Rebuilt render view of a hyperlight on one node. NEVER edited directly —
 * always rebuilt from the normalized `hyperlights` store (hydration/rebuild.js).
 */
export interface NodeHyperlightView extends CharRange {
  highlightID: string;
  annotation?: string;
  creator?: string | null;
  preview_nodes?: unknown[] | null; // sub-book preview snippets, forwarded opaquely
  is_user_highlight?: boolean;
  hidden?: boolean;
  time_since?: number;
}

/** Rebuilt render view of a hypercite on one node (see NodeHyperlightView). */
export interface NodeHyperciteView extends CharRange {
  hyperciteId: string;
  relationshipStatus: RelationshipStatus;
  citedIN: string[];
  time_since?: number;
  creator?: string | null;
  /** Ownership flag the client gate's bypass + singles mirror key off. Server-computed on
   *  pull; set `true` at local creation. `undefined` = unknown (legacy) — treated as "keep". */
  is_user_hypercite?: boolean;
}

/** A row in the `nodes` store. Key: [book, startLine]. */
export interface NodeRecord {
  book: BookId;
  startLine: number;
  chunk_id: ChunkId;
  /** data-node-id from the DOM — globally unique across books in Postgres,
   *  but NOT in IDB (parent + sub-book can share one; see the dual-book
   *  gotcha pinned in rebuild.characterization.test.js). */
  node_id: string | null;
  content: string;
  hyperlights: NodeHyperlightView[];
  hypercites: NodeHyperciteView[];
  footnotes: FootnoteRef[];
  citations?: CitationRef[];
}

// ── hyperlights / hypercites stores (normalized source of truth) ────

interface AnnotationRecordBase {
  book: BookId;
  /** data-node-ids this annotation spans (multiEntry-indexed). */
  node_id: string[];
  /** Per-node character ranges, keyed by data-node-id. */
  charData: Record<string, CharRange>;
  /** Bookkeeping for node deletion/recovery (batch.js + delete.js). */
  _orphaned_at?: number;
  _orphaned_from_node?: string;
  _deleted_nodes?: string[];
  /** Ghost anchor: nearest surviving PRECEDING node's data-node-id, captured at
   *  whole-node-deletion tombstone time (batch.ts). node_ids survive renumbering,
   *  so ghost position/nav derive from this instead of the frozen startLine. */
  _ghost_anchor_node?: string;
}

/** A row in the `hyperlights` store. Key: [book, hyperlight_id]. */
export interface HyperlightRecord extends AnnotationRecordBase {
  hyperlight_id: string;
  // A real synced DB column (varchar). Stored/forwarded only — never read for logic — so its runtime
  // type is mixed: written as a number on create, loaded as the varchar string from getHyperlights.
  // (Per-node character ranges live in `charData`; there is no top-level start/end char.)
  startLine?: number | string | null;
  highlightedText: string;
  highlightedHTML: string;
  annotation: string;
  // Written as `... || null` for anon users (see hyperlights/database.ts), so null is a real value.
  creator?: string | null;
  /** Client-LOCAL: the anon owner token, set on create so the save can prove ownership. The server
   *  strips it on read (getHyperlights), so a server-loaded record never carries it. */
  creator_token?: string | null;
  /** Sub-book preview snippets (annotation sub-book) — opaque array forwarded to the renderer. */
  preview_nodes?: unknown[] | null;
  is_user_highlight?: boolean;
  hidden?: boolean;
  time_since?: number;
  /** Server-computed visibility of the annotation sub-book's library row ('public' when absent).
   *  On locally-created records it carries the user's sticky default and is honored by the
   *  server ONLY at hyperlight-row creation; post-create the sole writer is the
   *  /db/sub-books/visibility endpoint (hyperlitContainer/hyperlightVisibilityControl.ts). */
  sub_book_visibility?: 'public' | 'private';
  /** Suggested edit: per-node replacement pairs keyed by data-node-id (charData's keys).
   *  `before` snapshots the span at suggestion time (highlightedText is live-maintained,
   *  so without it the original is lost on the next book edit); `after` is the proposal. */
  suggested_text?: Record<string, SuggestedEditPair> | null;
  /** Lifecycle: derived server-side (pending on propose, null on withdraw); the resolved
   *  states are written only by the book-owner /db/hyperlights/suggestion/resolve endpoint. */
  suggestion_status?: SuggestionStatus | null;
  /** @deprecated Denormalized JSON copy — phase-out (no new readers). */
  raw_json?: unknown;
}

/** One node's suggested replacement on a hyperlight (see HyperlightRecord.suggested_text). */
export interface SuggestedEditPair {
  before: string;
  after: string;
}

export type SuggestionStatus = 'pending' | 'accepted' | 'rejected' | 'liked';

/**
 * A row in the `hypercites` store. Key: [book, hyperciteId]. The normalized source of truth for a
 * citation (its embedded per-node render is `NodeHyperciteView` on `NodeRecord.hypercites[]`). Loaded
 * from DatabaseToIndexedDBController::getHypercites (→ ServerHyperciteRow) and saved via
 * DbHyperciteController. Per-node char ranges live in `charData` (AnnotationRecordBase).
 */
export interface HyperciteRecord extends AnnotationRecordBase {
  hyperciteId: string;
  hypercitedText?: string;
  hypercitedHTML?: string;
  citedIN: string[];
  relationshipStatus: RelationshipStatus;
  time_since?: number;
  /** Server-computed (getHypercites): creator username (null for anon) + whether it's the viewer's own. */
  creator?: string | null;
  is_user_hypercite?: boolean;
  /** @deprecated Denormalized JSON copy — phase-out (no new readers). */
  raw_json?: unknown;
}

// ── footnotes / bibliography / library stores ───────────────────────

/**
 * A row in the `footnotes` store. Key: [book, footnoteId]. The footnote's HTML body + its rendered
 * preview, loaded from DatabaseToIndexedDBController::getFootnotes (→ ServerFootnotesPayload, expanded
 * per footnoteId) and saved via DbFootnoteController. Traced by the `footnotes` type lens.
 * (The DB also has server-managed citation-matching columns — is_citation/source_id/match_* and the
 * server-set sub_book_id — which are NOT part of the client wire/store shape; `sources` is derived from them.)
 */
/**
 * One work a citation footnote was matched to (server: FootnoteSources). A scholarly work is its
 * `canonical_source_id` (resolved at open via best-version); a cited WEB page has no canonical and
 * arrives as its original `url` + page `title`. A bare string is the first shipped shape (a
 * canonical id) and may still sit in a browser's store.
 */
export type FootnoteSource =
  | string
  | { canonical_source_id: string }
  | { url: string; title?: string | null };

export interface FootnoteRecord {
  book: BookId;
  footnoteId: string;
  content?: string;
  /** Rendered preview snippets — an opaque array forwarded to the preview renderer. */
  preview_nodes?: unknown[] | null;
  /** READ-only, server-derived — the works this citation footnote was matched to (absent when
   *  none). Rendered as source links under the footnote; never written back. */
  sources?: FootnoteSource[] | null;
  /** ISO timestamps set client-side by the inserter / annotation save. */
  created_at?: string;
  updated_at?: string;
}

/**
 * A row in the `bibliography` store. Key: [book, referenceId]. A reference/citation: its formatted
 * content + the IDs that link it to a cited source. Loaded from
 * DatabaseToIndexedDBController::getBibliography (→ ServerBibliographyPayload, expanded per referenceId)
 * and saved via DbReferencesController. Traced by the `bibliography` type lens. (Server-managed
 * citation-matching columns — foundation_source/llm_metadata/match_* — are NOT in this client shape.)
 */
export interface BibliographyRecord {
  book: BookId;
  referenceId: string;
  content?: string;
  /** library.book of the cited version (legacy + canonical-with-version linking). */
  source_id?: string | number | null;
  /** canonical_source.id (uuid) when known (modern linking); resolved at click time. */
  canonical_source_id?: string | number | null;
  /** READ-only — derived server-side via leftJoin library.has_nodes (like library's is_owner). */
  source_has_nodes?: boolean | null;
  /** READ-only — the cited source_id is a WebFetch scrape stub (library.type='web_source'). Such stubs
   * are never opened as a readable source; the card links OUT to source_external_url instead. */
  source_is_web_stub?: boolean | null;
  /** READ-only — original URL of a WebFetch stub source (library.url), null unless source_is_web_stub. */
  source_external_url?: string | null;
  /** READ-only — the book author's human decision on the canonical match: 'user_verified' | 'user_rejected'.
   * Orthogonal to the pipeline's match_* fields; written only via the reference verify endpoint. */
  reference_match_method?: string | null;
  /** READ-only — when the reference decision was stamped (ISO). */
  reference_verified_at?: string | null;
  /** ISO timestamps set client-side by the citation inserter. */
  created_at?: string;
  updated_at?: string;
}

/**
 * The book creator's default annotation-gate flags, stored on `library.gate_defaults`
 * (jsonb). Mirrors the `custom` object of the gate filter (applyGateFilters /
 * getGatePreferences in DatabaseToIndexedDBController) — the per-book defaults a
 * reader inherits unless they override them.
 */
export interface GateDefaults {
  hideAI?: boolean;
  hideAnonymous?: boolean;
  hideNoAnnotation?: boolean;
}

/**
 * A row in the `library` store. Key: book. One book's bibliographic + display
 * metadata — loaded from DatabaseToIndexedDBController::getLibrary (→ ServerLibraryRow)
 * and saved back via DbLibraryController::upsert / bulkCreate.
 *
 * Pinned alongside serverSync's ServerLibraryRow; the two MUST agree on the wire
 * fields. Traced by the `library` type lens (visualisation TABLE_TYPES.library).
 */
/** Other editions of a work this viewer can see — see LibraryRecord.version_hint. */
export interface VersionHint {
  translations: number;
  versions: number;
  /** The original's book id when this book IS a translation and the original is visible. */
  original: string | null;
}

export interface LibraryRecord {
  book: BookId;
  title?: string | null;
  author?: string | null;
  bibtex?: string | null;
  fileName?: string | null;
  fileType?: string | null;
  journal?: string | null;
  note?: string | null;
  pages?: string | null;
  publisher?: string | null;
  school?: string | null;
  type?: string | null;
  url?: string | null;
  year?: string | null;
  creator?: string | null;
  /** ms epoch — publication/edit time. Never null in store: set to now() on load if missing. */
  timestamp?: number;
  /**
   * CLIENT-ONLY optimistic-concurrency token: the server `timestamp` this client last
   * knew (set on pull + after each successful sync). UNLIKE `timestamp` it is NOT bumped
   * by local edits — so the server can tell "you edited a version older than mine" and 409.
   * Not a server column; it travels in the sync payload as `base_timestamp`.
   */
  base_timestamp?: number;
  /** ms epoch of the last hyperlight/hypercite change (drives annotation-only sync). */
  annotations_updated_at?: number;
  visibility?: 'public' | 'private' | 'deleted';
  listed?: boolean;
  /** E2EE (docs/e2ee.md): content columns hold client-side ciphertext on the server. */
  encrypted?: boolean;
  /** The book's DEK wrapped by the owner's vault key (hlenc envelope; root books only). */
  wrapped_dek?: string | null;
  license?: string | null;
  custom_license_text?: string | null;
  /** custom licence: upstream terms page, or the owner's licence BOOK pinned at license_book_at (ms, server-owned). */
  license_url?: string | null;
  license_book?: string | null;
  license_book_at?: number | null;
  /** The work's licence as upstream stated it (harvested/imported works). Read-only. */
  work_license?: string | null;
  /** Content completeness of this version: 'verified_full' | 'partial' | 'unverified' | null. */
  completeness?: string | null;
  completeness_reason?: string | null;
  gate_defaults?: GateDefaults | null;
  /** Server-computed ownership flag — present on LOAD, never sent on save. */
  is_owner?: boolean;
  /** Bibliographic sub-fields — round-trip both ways (getLibrary returns them, upsert writes them). */
  volume?: string | null;
  issue?: string | null;
  booktitle?: string | null;
  chapter?: string | null;
  editor?: string | null;
  /** @deprecated Denormalized JSON copy (mirrors the top-level fields). Slated for
   *  removal; readers forward it, they don't dig in. Do not add new readers. */
  raw_json?: unknown;
  /**
   * Canonical / verified-source state (read-only on the client; written server-side by
   * CanonicalSourceMatcher / SourceVerificationController). Drives the source panel's
   * [check source] button vs the "✓ Verified" badge. `human_reviewed_at` + a linking
   * `canonical_match_method` (not 'user_rejected'/'no_match_v1') = a human-confirmed source.
   */
  canonical_source_id?: string | null;
  canonical_match_method?: string | null;
  canonical_match_score?: number | null;
  canonical_metadata_score?: number | null;
  human_reviewed_at?: string | null;
  /** Translation lineage: the book this copy was machine-translated from, and into what. */
  translated_from?: string | null;
  translation_target?: string | null;
  /** The MT model that made this copy (from the server's raw_json, sent top-level). */
  translation_model?: string | null;
  /** The book's declared language (BCP 47), when known. */
  language?: string | null;
  /**
   * Server-derived, PER VIEWER (RLS-counted): how many other editions this viewer can see,
   * re-read on every load. Drives the source panel's Versions row on its first frame. See
   * utilities/versionHint.ts and App\Services\Books\BookVersionsQuery::hint.
   */
  version_hint?: VersionHint | null;
  /**
   * Provenance for the source-panel categories + Librarian attribution (read-only).
   * `conversion_method='pdf_ocr_auto_raw'` / `creator='canonicalizer_v1'` mark an auto-version;
   * the identifiers build provider links; `canonical` (present when linked) carries the canonical's
   * `auto_version_book` (→ "Official source text" when it equals `book`) + its identifiers.
   */
  conversion_method?: string | null;
  foundation_source?: string | null;
  openalex_id?: string | null;
  doi?: string | null;
  open_library_key?: string | null;
  oa_url?: string | null;
  pdf_url?: string | null;
  canonical?: CanonicalRef | null;
}

/** The linked canonical_source, as returned (read-only) on the library record. */
export interface CanonicalRef {
  id: string;
  auto_version_book?: string | null;
  foundation_source?: string | null;
  openalex_id?: string | null;
  open_library_key?: string | null;
  doi?: string | null;
  oa_url?: string | null;
  source_url?: string | null;
  title?: string | null;
  author?: string | null;
  year?: number | string | null;
}

// ── sync queue / history log ────────────────────────────────────────

export type SyncOperationType = 'update' | 'delete' | 'hide';

/** Stores that can be queued for sync (queue.js key: `${store}-${book}-${id}`). */
export type SyncStore =
  | 'nodes'
  | 'hyperlights'
  | 'hypercites'
  | 'footnotes'
  | 'bibliography'
  | 'library';

/** Any store record carried through the sync queue (NodeRecord, HyperlightRecord, …). */
export type SyncRecordData = { book?: BookId } & object;

/**
 * Couples each sync store to the record shape it carries. This is the single
 * source of the store↔data correlation that makes SyncQueueItem a discriminated
 * union: `item.store === 'nodes'` narrows `item.data` to `NodeRecord`, etc.
 */
export interface SyncStoreRecordMap {
  nodes: NodeRecord;
  hyperlights: HyperlightRecord;
  hypercites: HyperciteRecord;
  footnotes: FootnoteRecord;
  bibliography: BibliographyRecord;
  library: LibraryRecord;
}

type SyncQueueItemFor<S extends SyncStore> = {
  store: S;
  id: string | number;
  type: SyncOperationType;
  data: SyncStoreRecordMap[S] | null;
  /** First-queued original state, preserved across re-queues (for undo). */
  originalData: SyncStoreRecordMap[S] | null;
};

/**
 * A queued sync operation. Discriminated over `store`, so a switch / `===` check
 * on `item.store` narrows `item.data` to that store's record type — no casts.
 */
export type SyncQueueItem = { [S in SyncStore]: SyncQueueItemFor<S> }[SyncStore];

/** Signature of queue.ts's queueForSync — for typing injected dependencies. */
export type QueueForSyncFn = <S extends SyncStore>(
  store: S,
  id: string | number,
  type?: SyncOperationType,
  data?: SyncStoreRecordMap[S] | Partial<SyncStoreRecordMap[S]> | null,
  originalData?: SyncStoreRecordMap[S] | Partial<SyncStoreRecordMap[S]> | null,
  skipRedoClear?: boolean,
) => void;

// 'stale' is TERMINAL: a batch the server rejected as out-of-date (409 STALE_DATA).
// retryFailedBatches only replays 'pending' | 'failed', so 'stale' parks the batch
// permanently instead of letting it re-POST → 409 → re-POST on every page load.
// 'forbidden' is TERMINAL for the same reason: the server refused the write (403 —
// this browser may not edit the book), so replaying it can only 403 again, and as a
// 'failed' row it used to block the replay of every batch queued behind it.
export type HistoryLogStatus = 'pending' | 'synced' | 'failed' | 'stale' | 'forbidden';

/** A row in the `historyLog` store. Key: id (autoIncrement). */
export interface HistoryLogEntry {
  id?: number;
  timestamp: number;
  bookId: BookId;
  status: HistoryLogStatus;
  payload: {
    book: BookId;
    /** Optimistic-concurrency base captured when this batch was queued (see LibraryRecord.base_timestamp). */
    base_timestamp?: number;
    updates: HistoryLogSide;
    deletions: HistoryLogSide;
  };
}

interface HistoryLogSide {
  nodes: PublicNode[];
  hypercites: HyperciteRecord[];
  hyperlights: HyperlightRecord[];
  footnotes: FootnoteRecord[];
  bibliography: BibliographyRecord[];
  library: LibraryRecord | null;
}

// ── client → server contract ────────────────────────────────────────

/**
 * The on-the-wire shape of a NODE, produced by toPublicNode() — what a NodeRecord
 * looks like in the client→server sync payload (and in historyLog payloads). The
 * `chunk_id` field is the lazy-load chunk it belongs to; this is a NODE, not a chunk.
 * (Named PublicChunk until 2026-06; the "chunk" was a fossil of the old `nodeChunks`
 * IndexedDB store, renamed to `nodes` in schema v22.)
 */
export interface PublicNode {
  book: BookId;
  startLine: number;
  node_id: string | null;
  content: string;
  hyperlights: NodeHyperlightView[];
  hypercites: NodeHyperciteView[];
  footnotes: FootnoteRef[];
  chunk_id: ChunkId;
}

type Deletion<T> = T & { _action: 'delete' | 'hide' };

/**
 * ⚠️ The exact body POSTed to /api/db/unified-sync — pinned field-for-field
 * by masterSync.characterization.test.js. Do not move a field without
 * changing the backend AND that test in the same commit.
 */
export interface UnifiedSyncPayload {
  book: BookId;
  nodes: Array<PublicNode | Deletion<PublicNode>>;
  hypercites: HyperciteRecord[];
  hyperlights: HyperlightRecord[];
  hyperlightDeletions: Array<Deletion<Partial<HyperlightRecord>>>;
  footnotes: FootnoteRecord[];
  footnoteDeletions: Array<Deletion<Partial<FootnoteRecord>>>;
  bibliography: BibliographyRecord[];
  bibliographyDeletions: Array<Deletion<Partial<BibliographyRecord>>>;
  library: LibraryRecord | null;
}
