#!/usr/bin/env python3
"""Did the CURRENT converter lose anything prod's copy of this book had?

A fixture freezes whatever the converter produced on the day it was captured, so a loss that
already happened when a case is pulled is recorded as correct and nothing ever flags it
(7260de2a, 2026-11-30: the interview note on p35 was in prod's copy, the code that captured the
fixture dropped it, and the suite stayed green). A case bundle carries prod's own conversion, so
the "before" picture exists — this compares it with a fresh local conversion of the same OCR:

  - a footnote definition prod had that the new output carries nowhere (lost note);
  - a marker prod linked to a note whose text the new output still prints, but now unlinked or
    linked to a different note (a DISAGREEMENT — reported, not counted as a loss: either side
    can be the wrong one);
  - a body sentence prod had that the new output does not contain (lost text).

Usage:
    python3 tests/conversion/prod_loss_check.py --bundle case.tar.gz --fixture <book-id>
    python3 tests/conversion/prod_loss_check.py --prod-md old/main-text.md --new-md new/main-text.md

Exit 0 = nothing lost, 1 = notes/text lost, 3 = only links differ (needs a look, often prod's
own mistake), 2 = could not check. Read-only.
"""
import argparse
import os
import re
import subprocess
import sys
import tarfile
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.dirname(os.path.dirname(HERE))

_DEF_RE = re.compile(r'(?m)^\[\^(\d+)\]:\s*(.*)$')
_MARKER_RE = re.compile(r'(?<!^)\[\^(\d+)\](?!:)', re.M)
_ANY_MARKER_RE = re.compile(r'\[\^\d+\]:?')
MIN_SENTENCE = 50      # folded characters; shorter fragments are too ambiguous to call lost
CTX = 40               # folded characters before a marker that identify its place


def fold(s):
    return re.sub(r'[\W_]+', '', s.lower())


def parse(md):
    defs = {n: fold(text)[:50] for n, text in _DEF_RE.findall(md)}
    body = _DEF_RE.sub('', md)
    links = {}
    for m in _MARKER_RE.finditer(md):
        ctx = fold(_ANY_MARKER_RE.sub('', md[max(0, m.start() - 120):m.start()]))[-CTX:]
        if len(ctx) == CTX:
            links.setdefault(ctx, defs.get(m.group(1)))
    return defs, body, links


_MARKUP_RE = re.compile(r'<[^>]*>|https?:[^\s<>")\]]*|www\.[^\s<>")\]]*|\$[^$\n]{0,80}\$')


def plain(s):
    """Markup, addresses and inline math out: prod copies carry raw `<a href=…>` anchors and
    attribute-mangled autolinks (`<https: 11="" 2016="" …>`) where the new text has a clean URL,
    and whether the PROSE survived never turns on how its link was spelled."""
    return _MARKUP_RE.sub(' ', s)


def fold_text(s):
    """For the sentence check only: digits dropped too. Prod copies carry markers the old code
    left as bare printed digits ('the master race'"52) that a later converter turns into links;
    whether a SENTENCE survived never turns on a number."""
    return re.sub(r'\d+', '', fold(s))


def sentences(body):
    text = _ANY_MARKER_RE.sub('', body)
    text = plain(re.sub(r'!\[[^\]]*\]\([^)]*\)', ' ', text))
    for para in text.split('\n'):
        for sent in re.split(r'(?<=[.!?])\s+', para):
            f = fold_text(sent)
            if len(f) >= MIN_SENTENCE:
                yield sent.strip(), f


WIN = 30               # folded characters per window in the "is most of it still there" test


def mostly_absent(folded, haystack, share=0.5):
    """True when more than `share` of `folded`'s windows appear nowhere in `haystack`.

    An exact or prefix match calls things lost that only CHANGED SHAPE: a fake note prod built
    from a whole body page opens with the running header ("GERALD M. MEIER The promotion of…",
    world2000world — the page is still in the body, the header is not); `$200^{\\text{th}}$`
    became "200th"; an autolink came back as `<https: …="">`. Text that is really gone is gone
    window after window."""
    wins = [folded[k:k + WIN] for k in range(0, max(1, len(folded) - WIN + 1), WIN)]
    gone = sum(1 for w in wins if w not in haystack)
    return gone > share * len(wins)


def compare(prod_md, new_md):
    p_defs, p_body, p_links = parse(prod_md)
    n_defs, n_body, n_links = parse(new_md)
    n_all = fold(_ANY_MARKER_RE.sub('', new_md))      # a marker's digits are not the text
    n_def_fps = set(n_defs.values())

    n_text = fold_text(plain(_ANY_MARKER_RE.sub('', new_md)))
    prod_def_text = {d: t for d, t in _DEF_RE.findall(prod_md)}
    lost_notes = [(n, fp) for n, fp in p_defs.items()
                  if fp and fp not in n_def_fps and fp not in n_all
                  and mostly_absent(fold_text(plain(prod_def_text[n])), n_text)]

    lost_links = []
    for ctx, fp in p_links.items():
        if not fp or ctx not in n_all:
            continue                        # prod's marker opened nothing, or the text moved
        if fp not in n_def_fps and fp not in n_all:
            continue                        # the note itself is lost: reported above
        got = n_links.get(ctx, 'MISSING')
        if got != fp:
            lost_links.append((ctx, fp, got))

    lost_text = [s for s, f in sentences(p_body) if f not in n_text and mostly_absent(f, n_text)]
    return lost_notes, lost_links, lost_text, prod_def_text


def convert_fixture(fixture, out_dir):
    cmd = [sys.executable, os.path.join(HERE, 'run_regression.py'), '--fixture', fixture,
           '--keep-output', out_dir, '--jobs', '1']
    env = dict(os.environ)
    env.pop('MISTRAL_OCR_API_KEY', None)
    subprocess.run(cmd, cwd=REPO, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for name in os.listdir(out_dir):
        path = os.path.join(out_dir, name, 'main-text.md')
        if fixture in name and os.path.isfile(path):
            return path
    return None


def bundle_main_text(bundle):
    with tarfile.open(bundle) as t:
        for member in ('./artifacts/main-text.md', 'artifacts/main-text.md'):
            try:
                return t.extractfile(member).read().decode('utf-8', 'replace')
            except (KeyError, AttributeError):
                continue
    return None


def main():
    ap = argparse.ArgumentParser(description=__doc__.split('\n')[0])
    ap.add_argument('--bundle')
    ap.add_argument('--fixture')
    ap.add_argument('--prod-md')
    ap.add_argument('--new-md')
    ap.add_argument('--show', type=int, default=6, help='examples per kind')
    args = ap.parse_args()

    if args.prod_md:
        prod_md = open(args.prod_md, encoding='utf-8').read()
    elif args.bundle:
        prod_md = bundle_main_text(args.bundle)
    else:
        ap.error('--bundle or --prod-md is required')
    if not prod_md:
        print('prod loss check: no main-text.md in the bundle — nothing to compare against')
        return 2

    if args.new_md:
        new_md = open(args.new_md, encoding='utf-8').read()
    elif args.fixture:
        with tempfile.TemporaryDirectory() as tmp:
            path = convert_fixture(args.fixture, tmp)
            if not path:
                print('prod loss check: the fixture did not convert — cannot compare')
                return 2
            new_md = open(path, encoding='utf-8').read()
    else:
        ap.error('--fixture or --new-md is required')

    lost_notes, lost_links, lost_text, prod_defs = compare(prod_md, new_md)
    if not (lost_notes or lost_links or lost_text):
        print('prod loss check: nothing prod had is missing')
        return 0
    # A link that opens a different note is a DISAGREEMENT, not a loss: two copies of the text
    # cannot say which is right, and on the 2026-11-30 archive batch prod was the wrong one in
    # every book checked (an old off-by-one: "(Marx, 1977: chapter 25)" opening the previous
    # note; f07b7fff's chapter 3 numbered one short). Text and notes that are gone ARE losses.
    unlinked = [x for x in lost_links if x[2] in (None, 'MISSING')]
    if lost_notes or lost_text:
        print('prod loss check: LOST {} note(s), {} sentence(s) that prod had; {} link(s) differ'.format(
            len(lost_notes), len(lost_text), len(lost_links)))
    else:
        print('prod loss check: nothing lost; {} link(s) open a different note than prod\'s'
              ' ({} now unlinked) — prod is often the wrong one, read a couple'.format(
                  len(lost_links), len(unlinked)))
    for n, _fp in lost_notes[:args.show]:
        print('  note [{}] {}'.format(n, prod_defs.get(n, '')[:110]))
    for s in lost_text[:args.show]:
        print('  text {}'.format(s[:110]))
    for ctx, fp, got in lost_links[:args.show]:
        print('  link …{} → {} (now {})'.format(ctx[-30:], fp[:40], 'unlinked' if got in (None, 'MISSING') else got[:40]))
    return 1 if (lost_notes or lost_text) else 3


if __name__ == '__main__':
    sys.exit(main())
