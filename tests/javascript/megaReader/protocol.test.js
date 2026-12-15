/**
 * Mega-reader protocol leaf: the anchor classifier decides which rendered reader elements
 * get a rail card + band, and which fragments share ONE card (a highlight split into
 * several <mark>s must band to a single card, the /q/ rule).
 */
import { describe, it, expect } from 'vitest';
import { classifyAnchor, isMegaMessage, isPhoneScreen, ANCHOR_SELECTOR } from '../../../resources/js/megaReader/protocol';

const el = (html) => {
  const d = document.createElement('div');
  d.innerHTML = html;
  return d.firstElementChild;
};

describe('classifyAnchor', () => {
  it('footnote sup', () => {
    expect(classifyAnchor(el('<sup fn-count-id="3" id="Fn123_ab">3</sup>'))).toEqual({ kind: 'footnote', key: 'fn:Fn123_ab' });
  });

  it('highlight fragments share a key; HL_overlap is not an identity', () => {
    const a = classifyAnchor(el('<mark class="HL_2 HL_1 HL_overlap">x</mark>'));
    const b = classifyAnchor(el('<mark class="HL_1 HL_2">y</mark>'));
    expect(a).toEqual({ kind: 'highlight', key: 'hl:HL_1+HL_2' });
    expect(b?.key).toBe(a?.key);
    expect(classifyAnchor(el('<mark class="HL_overlap">z</mark>'))).toBeNull();
  });

  it('source hypercite underline and citing ↗ link', () => {
    expect(classifyAnchor(el('<u class="couple" id="hypercite_abc">q</u>'))).toEqual({ kind: 'hypercite', key: 'hc:hypercite_abc' });
    expect(classifyAnchor(el('<a href="/other#hypercite_abc">↗</a>'))?.kind).toBe('hypercite');
  });

  it('citations: old in-text and Ref-id forms', () => {
    expect(classifyAnchor(el('<a class="in-text-citation" href="#smith2020">Smith</a>'))).toEqual({ kind: 'citation', key: 'cit:smith2020' });
    expect(classifyAnchor(el('<a id="Ref123" href="#">Smith</a>'))).toEqual({ kind: 'citation', key: 'cit:Ref123' });
  });

  it('plain links and text are not anchors', () => {
    expect(classifyAnchor(el('<a href="/elsewhere">x</a>'))).toBeNull();
    expect(classifyAnchor(el('<p>x</p>'))).toBeNull();
  });

  it('ANCHOR_SELECTOR finds every kind the classifier accepts', () => {
    const root = document.createElement('div');
    root.innerHTML = '<sup fn-count-id="1" id="Fn1">1</sup><mark class="HL_1">a</mark><u class="poly" id="hypercite_x">b</u><a href="/b#hypercite_y">↗</a><a class="in-text-citation" href="#r">r</a><a href="/plain">p</a>';
    const found = [...root.querySelectorAll(ANCHOR_SELECTOR)].filter((e) => classifyAnchor(e));
    expect(found.length).toBe(5);
  });
});

describe('isMegaMessage', () => {
  it('accepts only the protocol types', () => {
    expect(isMegaMessage({ type: 'mega:open', book: 'b' })).toBe(true);
    expect(isMegaMessage({ type: 'mega:rail', collapsed: true })).toBe(true);
    expect(isMegaMessage({ type: 'other' })).toBe(false);
    expect(isMegaMessage(null)).toBe(false);
    expect(isMegaMessage('mega:open')).toBe(false);
  });
});

describe('isPhoneScreen — the wide reader is for desktops and tablets', () => {
  it('a phone is a phone in either orientation (a big phone held sideways is ~930px wide)', () => {
    expect(isPhoneScreen({ width: 390, height: 844 })).toBe(true);
    expect(isPhoneScreen({ width: 932, height: 430 })).toBe(true);
  });
  it('tablets and desktops are not (every iPad short side >= 744px)', () => {
    expect(isPhoneScreen({ width: 744, height: 1133 })).toBe(false);
    expect(isPhoneScreen({ width: 1366, height: 1024 })).toBe(false);
    expect(isPhoneScreen({ width: 2560, height: 1440 })).toBe(false);
  });
  it('an unknown screen (0×0) is not treated as a phone', () => {
    expect(isPhoneScreen({ width: 0, height: 0 })).toBe(false);
  });
});
