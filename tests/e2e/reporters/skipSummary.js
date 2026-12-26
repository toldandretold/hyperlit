// @ts-check
//
// End-of-run SKIP SUMMARY. A skipped e2e test reads as green in a quick glance
// at the HTML report, and the suite used to carry tests that had silently never
// run for months (missing env var, failed seed, a dev worker in the way). This
// reporter prints every skipped test grouped by its reason, so a skip is
// something you SEE at the end of every run instead of something you have to
// remember to look for.
//
// Also prints what is deliberately NOT in this run, so the side suites are not
// forgotten either.

/** @implements {import('@playwright/test/reporter').Reporter} */
export default class SkipSummaryReporter {
  constructor() {
    /** @type {Map<string, string[]>} reason → test titles */
    this.byReason = new Map();
    this.total = 0;
    this.ran = 0;
  }

  // FALSE on purpose: returning true tells Playwright a terminal reporter is
  // configured, which suppresses its default line/list output entirely.
  printsToStdio() {
    return false;
  }

  /**
   * @param {import('@playwright/test/reporter').TestCase} test
   * @param {import('@playwright/test/reporter').TestResult} result
   */
  onTestEnd(test, result) {
    this.ran++;
    if (result.status !== 'skipped') return;
    // Only count the FINAL attempt (retries would otherwise double-list).
    if (result.retry < test.retries && test.outcome() !== 'skipped') return;
    const skipAnn = [...result.annotations, ...test.annotations].find((a) => a.type === 'skip' || a.type === 'fixme');
    // No skip annotation at all = the test never STARTED: Playwright reports a
    // test left unrun by an earlier failure in its serial group as "skipped"
    // with no annotation (a test.skip() always leaves one, even description-
    // less). Saying "(no reason given)" there read like an unexplained skip to
    // chase (user-page phase 7 after phase 6 failed, 2026-12-24).
    const reason = skipAnn
      ? (skipAnn.description || '(no reason given)').trim()
      : 'did not run — an earlier test in its serial group failed';
    const project = test.parent?.project()?.name || '?';
    const file = test.location.file.replace(/^.*\/specs\//, '');
    const title = `[${project}] ${file}:${test.location.line} › ${test.title}`;
    if (!this.byReason.has(reason)) this.byReason.set(reason, []);
    this.byReason.get(reason).push(title);
    this.total++;
  }

  onEnd() {
    if (this.ran === 0) return; // --list, or nothing matched: nothing to summarise
    const lines = [];
    lines.push('');
    lines.push('══════════ e2e skip summary ══════════');
    if (this.total === 0) {
      lines.push('  No tests skipped.');
    } else {
      lines.push(`  ${this.total} test(s) skipped:`);
      const sorted = [...this.byReason.entries()].sort((a, b) => b[1].length - a[1].length);
      for (const [reason, titles] of sorted) {
        lines.push('');
        lines.push(`  ⊘ ${reason}  (${titles.length})`);
        for (const t of titles.slice(0, 12)) lines.push(`      ${t}`);
        if (titles.length > 12) lines.push(`      … and ${titles.length - 12} more`);
      }
    }
    lines.push('');
    lines.push('  Not in this run (by design):');
    lines.push('    • npm run test:perf            — bundle-size + user-page latency; needs a PRODUCTION build');
    lines.push('    • npm run test:e2e:seed-crossbook — re-seeds the cross-book hypercite fixture (only when it breaks)');
    lines.push('    • RUN_LIVE_SPEND=1 / RUN_AI_BRAIN_LIVE=1 — real paid LLM calls');
    lines.push('');
    console.log(lines.join('\n'));
  }
}
