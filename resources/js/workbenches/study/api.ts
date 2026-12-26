/**
 * Typed fetch layer for /maintainer/study (see Maintainer\StudyConsoleController).
 * Every POST carries the CSRF pair via shared/http.ts, matching the other
 * maintainer consoles.
 */

import { getJson, postJson } from '../shared/http';

export interface BookSummary {
  slug: string;
  arm: 'synthetic' | 'retracted' | 'control';
  /** paste | pdf | epub | docx — what distinguishes rows of the same work in a pathway corpus. */
  pathway?: string | null;
  title: string;
  run_id: string | null;
  run_status: string;
  counts: { total: number; flagged: number; adjudicated: number };
}

export interface CorpusSummary {
  corpus: string;
  frozen: boolean;
  books: BookSummary[];
}

export interface TriageInfo {
  status: string;
  invented_tokens: string;
  diffs: string;
}

export interface Adjudication {
  gt_id: string | null;
  referenceId: string | null;
  run_id: string | null;
  /** Question 1 — is the cited work real / cited correctly. See verdictAxes.ts REFERENCES. */
  reference: string;
  /** What a `details_wrong` citation gets wrong (author / title / year / venue). */
  reference_errors?: string[];
  /** For `details_wrong`: what the citation should have said, and how the reviewer knows. */
  reference_correction?: string | null;
  /** With scope `none`: the claim is real but belongs to a different work. */
  from_other_work?: boolean;
  /** DERIVED by the server from `reference` + `supported_scope` — what scoring reads. */
  label: string;
  cause: string | null;
  note: string | null;
  found_url?: string | null;
  /** Yes/no shadow of `reference`, kept for dataset.csv. */
  reference_exists?: boolean | null;
  /** Did the resolver land on the cited WORK? Mirrors AdjudicationStore::SOURCE_MATCHES. */
  source_match?: 'same_work' | 'different_work' | null;
  adjudicated_at: string;
  adjudicated_by: string;
  /** Question 2 — what the cited work actually supports. */
  supported_scope?: string | null;
  /**
   * Verbatim quotes from the source backing this verdict — what turns a human
   * label from an assertion into something showable. Stamped separately from
   * the verdict because it is routinely added in a later sitting.
   */
  evidence?: string | null;
  /** Where in the source — "p. 412", "0:01–1:51, auto-captions". */
  evidence_locator?: string | null;
  evidenced_at?: string | null;
  evidenced_by?: string | null;
}

/** Cap on quoted evidence — mirrors AdjudicationStore::EVIDENCE_MAX_CHARS. */
export const EVIDENCE_MAX_CHARS = 1500;

/** Cap on the verdict note — mirrors AdjudicationStore::NOTE_MAX_CHARS. */
export const NOTE_MAX_CHARS = 10000;

/** Per-book single-citation re-run status (the file StudyCitationRerunJob maintains). */
export interface RerunStatus {
  status: 'queued' | 'running' | 'completed' | 'failed' | null;
  citation?: string;
  run_id?: string;
  reference_id?: string;
  error?: string;
}

export interface ClaimSource {
  found: boolean;
  book_id: string | null;
  title: string | null;
  author: string | null;
  year: string | number | null;
  url: string | null;
  doi: string | null;
  match_method: string | null;
  match_score: string | number | null;
  /** Identity-certain match whose YEAR diverges from the printed one — edition/reprint or wrong printed details. */
  edition_mismatch?: { printed_year?: number | null; record_year?: number } | null;
  /** Chapter-in-edited-volume accepted past a divergent year because the record's container agrees with the printed volume. */
  container_corroborated?: {
    printed_container?: string; record_container?: string; via?: string;
    printed_year?: number | null; record_year?: number | null;
  } | null;
  /**
   * The source we verified against is NOT the work this claim is about — so the verdict is void,
   * not negative. `cause` says which of the three ways it happened.
   */
  work_mismatch?: {
    cited_title?: string; matched_title?: string;
    cited_year?: number | null; matched_year?: number | null; overlap?: number;
    cause?: 'multi_work' | 'identifier' | 'title_search';
    matched_work_position?: number; total_works?: number;
  } | null;
  verification_tier: string | null;
  evidence_type: string | null;
  /** The passages the verifier was actually shown, in rank order. */
  passages: { node_id?: string | null; text?: string | null; rank?: number | null }[];
  /** library.completeness for the resolved source (verified_full/partial/unverified). */
  content_grade: string | null;
  /** Plain-English "what the source text actually is" — WebTextAcquirer::describeGrade. */
  content_grade_note: string | null;
  /** 'rejected' means the URL hosts a DIFFERENT article than the one cited. */
  web_status: string | null;
  /** Why the resolver could not read the citation's URL, when it could not. */
  fetch_outcome: {
    outcome: string;
    reason: string | null;
    http_status: number | null;
    channel: string | null;
    url: string | null;
    /** Title the refused page/video itself declared — a match with the citation confirms the reference EXISTS. */
    title?: string | null;
  } | null;
  /**
   * How much text our extraction actually KEPT for this source. The verifier is only ever shown
   * a few passages, so this is what separates "the model misread the source" from "we handed the
   * model 400 characters of navigation rail". Null when no source book was resolved.
   */
  stored: { nodes: number; chars: number } | null;
}

/** One station of a citation's resolution path (vocabulary: ResolutionLadderMap stage ids). */
export interface PathStep {
  stage: string;
  outcome: string;
  title: string;
  label_plain: string;
  label_dev: string;
  code_ref?: string;
  source_url?: string;
  recorded: boolean;
  method?: string;
  score?: number;
  reason?: string;
  detail?: Record<string, unknown>;
}

/**
 * WHICH WORK a rail was chasing. A multi-work footnote runs several independent ladders that
 * look identical on screen, so every rail is headed by its work. `searched` is TRI-STATE:
 * true = a rail was recorded, false = it definitively never ran (no title ⇒ skipped by pool
 * expansion, see `skipped`), null = unknown (pre-trace row, or a resolving parent retired its
 * subs) — null must never render as "never searched".
 */
export interface PathWork {
  position: number;
  total: number;
  /** Pre-composed heading: `Author (Year) “Title”`, elided past 110 chars. */
  label: string;
  title: string | null;
  author: string | null;
  year: string | null;
  type: string | null;
  searched: boolean | null;
  skipped: string | null;
  /** The sub's persisted outcome (`matched` | `no_match`), when the scan recorded one. */
  status: string | null;
}

export interface ClaimRow {
  key: string;
  referenceId: string | null;
  node_id: string | null;
  citation_row: string | null;
  verdict: string;
  truth_claim: string | null;
  contextualised_claim: string | null;
  /** Where the claim text came from: 'llm' | 'span_scoped' | 'span_fallback' | 'span_backfill'. */
  claim_source: string | null;
  bib_citation: string | null;
  /** "Refers to: …" for a linked ibid/short form, or the honest could-not-link note. */
  short_form_of: string | null;
  /**
   * The citation's path through resolution — the per-wave trace decorated with the ladder map's
   * labels and GitHub code links (built by CitationPath, the same builder the reader report
   * uses). `recorded: false` means the row predates tracing or was pre-routed with only a
   * synthesized step: render "not recorded", NEVER "did not run".
   */
  path: {
    steps: PathStep[];
    subs: Record<string, PathStep[]>;
    recorded: boolean;
    /** Rail key ('steps' | 'subN') => the work that rail resolved. Empty for single-work entries. */
    works: Record<string, PathWork>;
  };
  llm_metadata: Record<string, unknown> | null;
  llm_verdict: { support?: string; summary?: string; reasoning?: string } | null;
  source: ClaimSource;
  source_material_sent: string | null;
  gt: {
    gt_id: string;
    label: string;
    footnote_marker: string | null;
    corruption_meta: Record<string, unknown> | null;
    /** Evidence already APPLIED into ground truth (the adjudication holds the editable copy). */
    evidence?: string | null;
    evidence_locator?: string | null;
  } | null;
  triage: TriageInfo | null;
  adjudication: Adjudication | null;
  anchor_warning: string | null;
}

export interface BookPayload {
  corpus: string;
  frozen: boolean;
  slug: string;
  arm: string;
  pathway: string;
  source_markdown: string | null;
  source_file: string | null;
  provenance: Record<string, unknown>;
  source_book_id: string | null;
  run_id: string | null;
  run_status: string;
  claims: ClaimRow[];
  counts: { total: number; flagged: number; adjudicated: number };
}

export interface PdfHit {
  page: number;
  snippet: string;
}

export interface NodeHit {
  node_id: string;
  snippet: string;
}

export interface NodeSearchResult {
  query: string;
  hits: NodeHit[];
  truncated: boolean;
}

export interface PdfSearchResult {
  pdf_book_id: string;
  query: string;
  hits: PdfHit[];
  truncated: boolean;
}

function corpusQs(corpus: string): string {
  return `?corpus=${encodeURIComponent(corpus)}`;
}

export const api = {
  books: (corpus: string) =>
    getJson<CorpusSummary>(`/api/maintainer/study/books${corpusQs(corpus)}`),

  claims: (corpus: string, slug: string) =>
    getJson<BookPayload>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}${corpusQs(corpus)}`,
    ),

  adjudicate: (
    corpus: string,
    slug: string,
    body: {
      key: string;
      /** Question 1. The label is derived server-side from this and supported_scope. */
      reference: string;
      reference_errors?: string[];
      reference_correction?: string | null;
      /** Question 2 — see AdjudicationStore::SUPPORTED_SCOPES. */
      supported_scope?: string | null;
      from_other_work?: boolean;
      cause: string | null;
      note: string | null;
      found_url: string | null;
      /** Did the resolver land on the cited WORK? See AdjudicationStore::SOURCE_MATCHES. */
      source_match?: string | null;
      /** Quotes from the source backing this verdict. */
      evidence?: string | null;
      evidence_locator?: string | null;
      referenceId: string | null;
      run_id: string | null;
    },
  ) =>
    postJson<{ ok?: boolean; adjudication?: Adjudication; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/adjudicate${corpusQs(corpus)}`,
      body,
    ),

  /**
   * Attach or clear the evidence on an EXISTING verdict, without re-making it —
   * evidence is routinely added in a later sitting than the verdict it backs.
   */
  putEvidence: (
    corpus: string,
    slug: string,
    body: { key: string; evidence: string | null; evidence_locator: string | null },
  ) =>
    postJson<{ ok?: boolean; adjudication?: Adjudication; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/evidence${corpusQs(corpus)}`,
      body,
    ),

  /** "Is the URL we found the right one?" onto an EXISTING verdict — see AdjudicationStore::putSourceMatch. */
  putSourceMatch: (corpus: string, slug: string, body: { key: string; source_match: string | null }) =>
    postJson<{ ok?: boolean; adjudication?: Adjudication; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/source-match${corpusQs(corpus)}`,
      body,
    ),

  retract: (corpus: string, slug: string, key: string) =>
    postJson<{ ok?: boolean; removed?: boolean; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/retract${corpusQs(corpus)}`,
      { key },
    ),

  checkLink: async (
    url: string,
  ): Promise<{
    status: number;
    data: {
      ok?: boolean;
      reachable?: boolean;
      /** The stored link text was not a URL at all — a conversion defect, not link rot. */
      unparsable?: boolean;
      /** We repaired a malformed stored URL before checking; `checked_url` is what was probed. */
      repaired?: boolean;
      checked_url?: string;
      status?: number;
      category?: 'ok' | 'dead' | 'blocked' | 'server_error';
      dead?: boolean;
      soft404?: boolean;
      paywalled?: boolean;
      /** Named bot-challenge header when the host served one (can arrive on a 2xx). */
      challenge?: string | null;
      matched_phrase?: string | null;
      title?: string | null;
      final_url?: string | null;
      error?: string;
    };
  }> => {
    const res = await fetch(`/api/maintainer/study/check-link?url=${encodeURIComponent(url)}`, {
      credentials: 'include',
    });
    const data = (await res.json().catch(() => ({}))) as never;
    return { status: res.status, data };
  },

  rerun: (corpus: string, slug: string, citation: string) =>
    postJson<{ status?: string; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/rerun${corpusQs(corpus)}`,
      { citation },
    ),

  rerunStatus: (corpus: string, slug: string) =>
    getJson<RerunStatus>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/rerun-status${corpusQs(corpus)}`,
    ),

  flagConversion: (corpus: string, slug: string, reason: string, key: string | null) =>
    postJson<{ ok?: boolean; flag_id?: number; updated?: boolean; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/flag-conversion${corpusQs(corpus)}`,
      { reason, key },
    ),

  apply: (corpus: string, slug: string) =>
    postJson<{ ok?: boolean; applied?: number; skipped?: string[]; stale_mislinks?: string[]; error?: string }>(
      `/api/maintainer/study/books/${encodeURIComponent(slug)}/apply${corpusQs(corpus)}`,
      {},
    ),

  /** Record a human judgement of what we extracted from a cited URL. */
  flagExtraction: (body: {
    book: string; verdict: string; note?: string; key?: string; corpus?: string; slug?: string;
  }) => postJson<{ ok?: boolean; cleared?: boolean; report_count?: number; error?: string }>(
    '/api/maintainer/study/flag-extraction', body,
  ),

  /** `book` searches a RESOLVED SOURCE's stored nodes instead of the study copy's. */
  nodeSearch: async (
    corpus: string,
    slug: string,
    q: string,
    book?: string | null,
  ): Promise<{ status: number; data: NodeSearchResult & { error?: string } }> => {
    const res = await fetch(
      `/api/maintainer/study/node-search/${encodeURIComponent(slug)}${corpusQs(corpus)}&q=${encodeURIComponent(q)}`
      + (book ? `&book=${encodeURIComponent(book)}` : ''),
      { credentials: 'include' },
    );
    const data = (await res.json().catch(() => ({}))) as NodeSearchResult & { error?: string };
    return { status: res.status, data };
  },

  pdfSearch: async (
    corpus: string,
    slug: string,
    q: string,
  ): Promise<{ status: number; data: PdfSearchResult & { error?: string } }> => {
    const res = await fetch(
      `/api/maintainer/study/pdf-search/${encodeURIComponent(slug)}${corpusQs(corpus)}&q=${encodeURIComponent(q)}`,
      { credentials: 'include' },
    );
    const data = (await res.json().catch(() => ({}))) as PdfSearchResult & { error?: string };
    return { status: res.status, data };
  },
};
