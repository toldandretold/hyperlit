/**
 * Conversion-lint presentation, as pure functions (a zero-import leaf, like articleFilters.ts).
 *
 * The server ranks every lane by the structural defects its stored nodes show
 * (App\Services\Conversion\ConversionLint). This file turns that payload into what the console
 * prints: plain-word labels, a one-line summary per lane, and the worst-first ordering of the
 * article list. No DOM here, so the words and the ordering are testable on their own.
 */

export interface LintFinding {
  detector: string;
  /** The node's positional id — '' when the finding has no single node (a journal-wide one). */
  startLine: string;
  /**
   * startLine is not the finding itself but the nearest place to it: an orphaned definition
   * kept only in the footnotes table lands beside its nearest linked neighbour's marker.
   */
  near?: boolean;
  excerpt: string;
  key: string;
  /** Not in the snapshot: this reconvert introduced it. */
  is_new: boolean;
  /** A human looked and said it is real — it is in the lane's note and rides the case bundle. */
  confirmed: boolean;
  /**
   * Not the converter's doing: the source prints it this way. Set by the lint where the book's
   * own source shows it, or by a person. Listed for the record and never scored.
   */
  cause?: 'source';
  /** `cause` came from a person's verdict (so it can be withdrawn), not from the lint. */
  source_verdict?: boolean;
}

/** What a human can say about a finding; null withdraws the verdict. */
export type LintVerdict = 'real' | 'false_alarm' | 'source' | null;

export interface BookLint {
  score: number;
  counts: Record<string, number>;
  /** Capped by the server; `findings_total` is the real number. */
  findings: LintFinding[];
  findings_total: number;
  new: number;
  confirmed: number;
  /** Judged false alarms: counted nowhere above, listed so the verdict can be undone. */
  dismissed: Array<Omit<LintFinding, 'is_new' | 'confirmed'>>;
}

export interface LintCompare {
  taken_at: string;
  taken_by: string | null;
  books: number;
  compared: number;
  /** Books whose content has changed since the snapshot — how much of the journal this is about. */
  changed: number;
  /** Books in the snapshot with no content right now: still queued behind a reconvert. */
  waiting: number;
  detectors: Record<string, [number, number]>;
  gone: number;
  new_total: number;
  new_books: number;
}

/** Just enough of a lane / article for the ranking. */
export interface LintableLane {
  book: string;
  is_version: boolean;
}

export interface LintableArticle {
  lanes: LintableLane[];
}

/**
 * Detector → the words the console shows. Ordered worst first (the server's weights), which is
 * also the order a summary lists them in. An unknown detector still renders, under its raw key —
 * a new one added server-side must not silently vanish from the page.
 */
export const DETECTOR_LABELS: Record<string, { label: string; hint: string }> = {
  wrong_note_link: {
    label: 'marker opens the wrong footnote',
    hint: 'The PDF prints one number at this place in the text and another in front of the note this marker opens. The worst kind of fault: a reader is sent to the wrong note.',
  },
  lost_text: {
    label: 'text missing from the book',
    hint: 'A run of a PDF page\'s text (about a paragraph or more) that is nowhere in the converted book. Shown where the text before it ends.',
  },
  lost_page: {
    label: 'source page missing from the book',
    hint: 'Most of one source page\'s paragraphs are nowhere in the book — a chapter lost in stitching or conversion. The finding names the page\'s address on the source site.',
  },
  marker_lost: {
    label: 'note marker the source has and the book lacks',
    hint: 'The source prints a note marker after these words; the book has the words but no marker there, so the reader cannot reach the note.',
  },
  lost_image: {
    label: 'images missing',
    hint: 'The source has more images than the book. On marxists.org some "images" are statistical tables, so a lost one is lost content.',
  },
  mojibake: {
    label: 'garbled characters',
    hint: 'Text read in the wrong character set: "Kolâ€™man" for "Kol’man", "Ã¼ber" for "über". A reconvert repairs marxists.org texts.',
  },
  site_furniture: {
    label: 'website furniture in the text',
    hint: 'A line that belongs to the source website, not the work: "Last updated on: 28.12.2006", an archive banner, a prev / next / index line.',
  },
  empty_notes_section: {
    label: 'notes heading with nothing under it',
    hint: 'A "Notes" or "Footnotes" heading followed straight away by the next section — the notes were removed from the text and not printed here.',
  },
  repeated_passage: {
    label: 'passage printed twice',
    hint: 'Four or more paragraphs in a row printed again in the same order — usually a source page stitched in twice.',
  },
  lost_link_text: {
    label: 'words deleted with a link',
    hint: 'A hole where a link\'s words were: "(See )" for "(See Note 40)", or an entry opening ", Helmuth von…" with its name gone. The converter removed the link together with its text.',
  },
  duplicate_note_number: {
    label: 'one number, two notes',
    hint: 'Two markers show the same number but open different notes — usually the source\'s own number kept beside the book\'s numbering.',
  },
  word_marker: {
    label: 'a word used as a note marker',
    hint: 'A marker such as "[Karageorgevitch]" — a name link or glossary entry the converter took for a footnote.',
  },
  rule_heading: {
    label: 'heading with no words',
    hint: 'A heading made only of rule characters, such as "____" or ". . . ." — a typeset divider shown as a blank entry in the contents.',
  },
  body_footnote_twin: {
    label: 'footnote text in the body',
    hint: 'A body paragraph that opens with a note number and carries that footnote\'s own text — the note was left in the body as well as (or instead of) being linked.',
  },
  fragment_blockquote: {
    label: 'false blockquote',
    hint: 'A blockquote that starts lower-case right after a paragraph that stopped mid-sentence — text split at a page break and wrapped as a quotation.',
  },
  split_sentence: {
    label: 'split sentence',
    hint: 'A paragraph that starts lower-case right after one that stopped mid-sentence — one paragraph cut in two, usually at a page break.',
  },
  unmapped_source_style: {
    label: 'source style we do not carry over',
    hint: 'The source starts a block mid-sentence and styles it with a class the converter ignores, such as p.quotex. On marxists.org a displayed quotation is marked only by a class (p.quoteb), so an unknown one reads as a sentence cut in two. Tell the converter what the class means.',
  },
  orphan_definition: {
    label: 'footnote nobody points to',
    hint: 'A footnote definition with no marker in the text — the marker was lost.',
  },
  missing_definition: {
    label: 'marker with no footnote',
    hint: 'A footnote marker in the text whose definition is missing.',
  },
  raw_marker: {
    label: 'unconverted marker',
    hint: 'A raw footnote marker such as [^7] left in the text.',
  },
  note_keeps_marker: {
    label: 'note repeats its own marker',
    hint: 'A footnote that still opens with the source\'s marker, such as "[****] **** In the manuscript" — the marker was not recognised and stripped.',
  },
  unconverted_note_link: {
    label: 'link that looks like a note marker',
    hint: 'An in-page link whose whole text is a marker such as "[*1]" or "**" — probably a footnote the converter did not recognise.',
  },
  dead_internal_link: {
    label: 'in-page link that lands nowhere',
    hint: 'A contents entry or cross-reference whose target is in no paragraph of the book — the source\'s anchor was lost in conversion.',
  },
  bare_superscript_number: {
    label: 'raised number that is not a link',
    hint: 'A superscript number after a word or full stop that is not a footnote link (fractions and exponents are ignored) — possibly a note marker the source never linked.',
  },
  long_heading: {
    label: 'very long heading',
    hint: 'A sub-heading over 160 characters — usually a paragraph promoted to a heading.',
  },
  glued_heading_digit: {
    label: 'heading ends in a digit',
    hint: 'A heading like "Introduction1" — a footnote marker that was not converted.',
  },
  colon_heading: {
    label: 'heading ends in a colon',
    hint: 'A heading ending in ":" — usually a list lead-in promoted to a heading.',
  },
  chrome_leak: {
    label: 'page header/footer in the text',
    hint: 'A short string repeated across this journal\'s articles — a running header or footer glued into the text.',
  },
  marker_far_from_note: {
    label: 'marker and its note on different pages',
    hint: 'This journal prints notes at the foot of the page, and this marker\'s note is printed on some other page — possibly the wrong note.',
  },
  marker_out_of_order: {
    label: 'marker out of sequence',
    hint: 'A footnote marker numbered lower than the one before it in reading order — sometimes a misnumbered marker, sometimes a note in a table or caption.',
  },
  orphan_unrecoverable: {
    label: 'footnote the PDF has no marker for',
    hint: 'A footnote definition with no marker in the text, and the PDF\'s own text carries no marker for it either — not something a converter fix can link. Listed for the record; it does not count towards a book\'s score.',
  },
};

const DETECTOR_ORDER = Object.keys(DETECTOR_LABELS);

/** The count key of findings attributed to the source: "split_sentence@source". */
const SOURCE_SUFFIX = '@source';

export function detectorLabel(detector: string): string {
  if (detector.endsWith(SOURCE_SUFFIX)) {
    return `${detectorLabel(detector.slice(0, -SOURCE_SUFFIX.length))} (as the source prints it)`;
  }
  return DETECTOR_LABELS[detector]?.label ?? detector;
}

/** Known detectors in severity order, then any the page has never heard of. */
function ordered(detectors: string[]): string[] {
  // The source's own come last, in the same order among themselves: they are not ours to fix.
  const rank = (d: string): number => {
    const fromSource = d.endsWith(SOURCE_SUFFIX);
    const i = DETECTOR_ORDER.indexOf(fromSource ? d.slice(0, -SOURCE_SUFFIX.length) : d);
    return (i === -1 ? DETECTOR_ORDER.length : i) + (fromSource ? DETECTOR_ORDER.length + 1 : 0);
  };
  return [...detectors].sort((a, b) => rank(a) - rank(b) || a.localeCompare(b));
}

/** "false blockquote ×2, footnote nobody points to ×1" — worst kind first. */
export function summarize(counts: Record<string, number>): string {
  return ordered(Object.keys(counts).filter((d) => (counts[d] ?? 0) > 0))
    .map((d) => `${detectorLabel(d)} ×${counts[d] ?? 0}`)
    .join(', ');
}

/**
 * The lint an ARTICLE is judged by: its promoted lane's, because that is what readers get. A
 * losing sibling's problems are not the article's — they are why it lost. With no promoted lane
 * linted (nothing promoted yet, or it is still converting) the worst lane stands in.
 */
export function articleLint(
  article: LintableArticle,
  lint: ReadonlyMap<string, BookLint>,
): BookLint | null {
  const promoted = article.lanes.find((l) => l.is_version && lint.has(l.book));
  if (promoted) return lint.get(promoted.book) ?? null;

  let worst: BookLint | null = null;
  for (const lane of article.lanes) {
    const found = lint.get(lane.book);
    if (found && (!worst || found.score > worst.score)) worst = found;
  }
  return worst;
}

/**
 * Articles with something to look at, worst first. Findings a reconvert INTRODUCED outrank any
 * score: one new problem in a clean article is the regression the comparison exists to catch,
 * and it must not sit below an article that has merely always been messy. Ties keep the list's
 * existing order (most-cited first), so the sort is stable on purpose.
 */
export function worstFirst<T extends LintableArticle>(
  articles: T[],
  lint: ReadonlyMap<string, BookLint>,
): T[] {
  return articles
    .map((article, index) => ({ article, index, found: articleLint(article, lint) }))
    .filter((row) => row.found !== null && row.found.score > 0)
    .sort((a, b) => (b.found!.new - a.found!.new)
      || (b.found!.score - a.found!.score)
      || (a.index - b.index))
    .map((row) => row.article);
}

/** One problem type present in the list: how many articles carry it, and how many times. */
export interface DetectorPresence {
  detector: string;
  label: string;
  articles: number;
  findings: number;
}

/**
 * Every problem type the given articles show, worst kind first — the choices of the
 * "problem type" picker. Counted on the lint each article is JUDGED by (articleLint), the same
 * one `byDetector` ranks on, so a choice never promises articles the list then cannot show.
 */
export function detectorsPresent<T extends LintableArticle>(
  articles: T[],
  lint: ReadonlyMap<string, BookLint>,
): DetectorPresence[] {
  const tally = new Map<string, { articles: number; findings: number }>();
  for (const article of articles) {
    const found = articleLint(article, lint);
    if (!found) continue;
    for (const [detector, n] of Object.entries(found.counts)) {
      if (!(n > 0)) continue;
      const t = tally.get(detector) ?? { articles: 0, findings: 0 };
      t.articles += 1;
      t.findings += n;
      tally.set(detector, t);
    }
  }
  return ordered([...tally.keys()]).map((detector) => ({
    detector,
    label: detectorLabel(detector),
    ...(tally.get(detector) as { articles: number; findings: number }),
  }));
}

/**
 * Only the articles showing one problem type, most of it first. Ties fall back to the overall
 * score and then the list's own order, so the sort is stable like `worstFirst`.
 */
export function byDetector<T extends LintableArticle>(
  articles: T[],
  lint: ReadonlyMap<string, BookLint>,
  detector: string,
): T[] {
  return articles
    .map((article, index) => ({ article, index, found: articleLint(article, lint) }))
    .map((row) => ({ ...row, n: row.found?.counts[detector] ?? 0 }))
    .filter((row) => row.n > 0)
    .sort((a, b) => (b.n - a.n)
      || ((b.found?.score ?? 0) - (a.found?.score ?? 0))
      || (a.index - b.index))
    .map((row) => row.article);
}

/** Only the articles a reconvert made worse. */
export function withNewFindings<T extends LintableArticle>(
  articles: T[],
  lint: ReadonlyMap<string, BookLint>,
): T[] {
  return articles.filter((a) => a.lanes.some((l) => (lint.get(l.book)?.new ?? 0) > 0));
}

export interface DetectorDelta {
  detector: string;
  label: string;
  before: number;
  after: number;
  direction: 'down' | 'up' | 'same';
}

/** Per-detector before → after, changed ones only, regressions first. */
export function detectorDeltas(compare: LintCompare): DetectorDelta[] {
  return ordered(Object.keys(compare.detectors))
    .map((detector): DetectorDelta => {
      const [before, after] = compare.detectors[detector] ?? [0, 0];
      return {
        detector,
        label: detectorLabel(detector),
        before,
        after,
        direction: after > before ? 'up' : after < before ? 'down' : 'same',
      };
    })
    .filter((d) => d.direction !== 'same')
    .sort((a, b) => Number(b.direction === 'up') - Number(a.direction === 'up'));
}

/** Totals for the one-line summary above the article list. */
export function lintTotals(lint: ReadonlyMap<string, BookLint>): { findings: number; books: number } {
  let findings = 0;
  let books = 0;
  for (const found of lint.values()) {
    if (found.findings_total > 0) books += 1;
    findings += found.findings_total;
  }
  return { findings, books };
}
