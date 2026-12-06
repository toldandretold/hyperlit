/**
 * An archive taken from a source site is cited AS that source in its panel:
 * "Marxists Internet Archive, <i>marxists.org</i>." — the title linking to the
 * site, no "maintainers", no Hyperlit branding, and no year (not "Unknown Year").
 * Server half: the source-site case in tests/Feature/Api/ArchiveSourcesTest.php.
 * Uses the REAL bibtex formatter (no mock), so the corporate-author braces and
 * the year-less path are exercised end to end.
 */
import { describe, it, expect, vi } from 'vitest';

vi.mock('../../../resources/js/utilities/auth/index', () => ({ getCurrentUserId: vi.fn(async () => null) }));

import { buildArchiveHtml } from '../../../resources/js/components/archivePanel/buildArchiveHtml';

const base = {
  displayName: 'Marxists Internet Archive', noun: 'archive', pageUrl: 'https://hyperlit.io/a/marxists-org',
  librarian: { label: 'Maintained by', name: 'Marxists Internet Archive maintainers', url: null }, audience: 'public',
  counts: { public_books: 2, export_books: 2, e2ee_skipped: 0 },
};

describe('archive panel citation for a sourced archive', () => {
  it('cites the source site, linked, with no year', async () => {
    const bibtex = '@misc{hyperlit-archive-marxists-org,\n  author = {{Marxists Internet Archive}},\n  title = {marxists.org},\n  url = {https://www.marxists.org/}\n}';
    document.body.innerHTML = await buildArchiveHtml({ ...base, bibtex });
    const cite = document.querySelector('#archive-content .citation');

    expect(cite.textContent.trim()).toBe('Marxists Internet Archive, marxists.org.');
    const link = cite.querySelector('a');
    expect(link.getAttribute('href')).toBe('https://www.marxists.org/');
    expect(link.textContent).toBe('marxists.org');
    expect(cite.textContent).not.toContain('Unknown Year');
  });

  it('an archive without a source keeps its dated Hyperlit citation', async () => {
    const bibtex = '@misc{k,\n  author = {Some Archive maintainers},\n  title = {Some Archive — Hyperlit archive},\n  year = {2026},\n  url = {https://hyperlit.io/a/some}\n}';
    document.body.innerHTML = await buildArchiveHtml({ ...base, bibtex });
    expect(document.querySelector('#archive-content .citation').textContent).toContain('(2026)');
  });
});
