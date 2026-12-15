/**
 * The surfaces that show container CONTENT (a highlight's author row and quote, a footnote,
 * an annotation sub-book): the container, its stacked layers, and the mega-reader's rail cards
 * (megaReader/rail.ts renders the container's own builders into a .mega-card).
 *
 * A control inside that content which needs "the panel I live in" — to host a click-catcher
 * overlay, to flip a dropdown that would overflow it, to find a sibling in the same panel —
 * asks with this selector, so a card behaves like a layer. Zero-import leaf.
 */
export const CONTENT_SURFACE_SEL = '#hyperlit-container, .hyperlit-container-stacked, .mega-card';
