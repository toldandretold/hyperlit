# Overlay surfaces MUST declare focus wiring

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Overlay surfaces MUST declare keyboard-focus wiring** → any new modal/popup/menu (class or id matching `-(overlay|backdrop|modal|sheet|menu)`) gets a focus trap (ContainerManager's `FOCUS_TRAP_CONTAINER_IDS` or `utilities/modalFocusTrap.ts`) and an entry in `tests/javascript/architecture/overlaySurfacesInventory.json`. *Guardrail:* `tests/javascript/architecture/overlaySurfaces.test.js`. Details: §"Overlay surfaces MUST declare focus wiring".

## Details

Modal panels that blur/block the page but let Tab wander the inert background (and give keyboard users no Escape) were the biggest class of keyboard-accessibility bugs found in the 2026-07 sweep (`docs/a11y-findings.md`). The fix mechanisms exist; the gate makes new surfaces impossible to ship unwired.

**When adding any transient surface (modal / popup / dropdown / bottom sheet), check:**
1. It has a focus trap: registry-managed containers go in `FOCUS_TRAP_CONTAINER_IDS` (`resources/js/components/utilities/containerManager.ts` — subclasses that override `openContainer`/`closeContainer` without `super` must call `_engageFocusTrap()` / `_releaseFocusTrap()` themselves); ad-hoc dialogs use `trapModalFocus()` from `resources/js/utilities/modalFocusTrap.ts` (release on EVERY close path). Simple confirm/alert flows should just use `components/dialog/dialog.ts` (already trapped).
2. The contract: focus seats inside on open; Tab cycles inside; Escape closes (unless the modal is deliberately blocking, e.g. integrity data-loss / recovery-code — then the trap swallows Escape); focus returns to the trigger on close. Stacked traps compose via `utilities/modalState.ts` — only the top modal owns the keys.
3. Register the surface in `tests/javascript/architecture/overlaySurfacesInventory.json` with its wiring status (`deferred:*` is allowed but is visible, reviewable debt).
4. If reachable by a real gesture, add it to the `MODAL_SURFACES` flow in `tests/e2e/specs/a11y/modal-surfaces.spec.js`; deep-state surfaces use the raw-vite direct-invoke pattern there.
5. **If the surface scrolls its own content — or is a list that could ever outgrow the screen** — give it a `max-height` + `overflow-y: auto` AND add its selector to `SCROLLABLE_OVERLAY_SEL` in `resources/js/scrolling/wheelScrollForwarder.ts`. That document-capture wheel handler forwards dead-zone scrolls to the page wrapper on home/user/reader/journal — an overlay not on the list has its mouse-wheel STOLEN (panel won't scroll; the page scrolls behind it). The forwarder is wheel-only; touch needs no forwarder because under `pointer: coarse` layout.css makes the wrapper full-width (see §"Touch devices: the scroller is full-width"). **DROPDOWNS AND MENUS COUNT** — the list reads as "big glass panels" but the recurring offender is a small body-mounted popup (shelf picker, filter menu, popover) that was never given a scroll box at all, so a long list runs off the bottom of the screen unreachable and the wheel falls through. The match is `closest()`, so listing the outer overlay covers any scroller nested inside it.

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/overlaySurfaces.test.js` scans `resources/css` class selectors and `resources/js` string literals for `-(overlay|backdrop|modal|sheet)` (+ `-menu` in CSS and `components/`) and fails on any name missing from the inventory, any stale entry, or an unknown wiring status. Live coverage: `tests/e2e/specs/a11y/modal-surfaces.spec.js` + `keyboard.spec.js` (manual, `npm run test:a11y`).
