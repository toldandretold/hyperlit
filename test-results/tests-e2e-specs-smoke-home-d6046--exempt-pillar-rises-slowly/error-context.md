# Instructions

- Following Playwright test failed.
- Explain why, be concise, respect Playwright best practices.
- Provide a snippet of code with the fix, if possible.

# Test info

- Name: tests/e2e/specs/smoke/home-lava-ceiling.spec.js >> home: risen lava respects the header ceiling; exempt pillar rises slowly
- Location: tests/e2e/specs/smoke/home-lava-ceiling.spec.js:34:1

# Error details

```
Error: page.goto: Protocol error (Page.navigate): Cannot navigate to invalid URL
Call log:
  - navigating to "/", waiting until "load"

```

# Test source

```ts
  1   | /**
  2   |  * The lava-rise ceiling: scrolling the homepage intro grows the lava hills,
  3   |  * but blobs that start BELOW the docked hero card must never crest more than
  4   |  * OVERSHOOT_PX above the card's bottom edge — the scrolled copy always sits
  5   |  * over lava while a dark band survives at the very top. The two already-tall
  6   |  * masses (clusters 0 and 4, `data-lava-capped="0"`) are exempt: they keep
  7   |  * rising, just slowly (riseAmount 130/110 vs the ~683 the pillar used to get).
  8   |  *
  9   |  * The clamp is applied AFTER the anim breathing (capRise in
  10  |  * lavaLampBackground.ts), so the ceiling assertion must hold at EVERY
  11  |  * animation phase — we sample it repeatedly while the lava keeps morphing.
  12  |  *
  13  |  * Geometry is viewport-dependent (preserveAspectRatio slice), so the viewport
  14  |  * is pinned. Constants mirror lavaLampBackground.ts (OVERSHOOT_PX = 40).
  15  |  */
  16  | import { test, expect } from '../../fixtures/navigation.fixture.js';
  17  | 
  18  | test.use({ reducedMotion: 'no-preference', viewport: { width: 1280, height: 720 } });
  19  | 
  20  | const OVERSHOOT_PX = 40;
  21  | const TOL = 6;
  22  | 
  23  | /** { id, capped, top } for every lava path, in one evaluate. */
  24  | async function snapshotBlobs(page) {
  25  |   return page.evaluate(() =>
  26  |     Array.from(document.querySelectorAll('.lava-lamp-bg path[data-lava]')).map(p => ({
  27  |       id: p.dataset.lava,
  28  |       capped: p.dataset.lavaCapped === '1',
  29  |       top: p.getBoundingClientRect().top,
  30  |     })),
  31  |   );
  32  | }
  33  | 
  34  | test('home: risen lava respects the header ceiling; exempt pillar rises slowly', async ({ page }) => {
  35  |   test.setTimeout(90_000);
  36  | 
> 37  |   await page.goto('/');
      |              ^ Error: page.goto: Protocol error (Page.navigate): Cannot navigate to invalid URL
  38  |   await page.waitForLoadState('networkidle');
  39  | 
  40  |   // boot: lava present, every path labelled; clusters 0+4 (n:10 each) exempt
  41  |   await expect(page.locator('.lava-lamp-bg path[data-lava]').first()).toBeAttached();
  42  |   expect(await page.locator('.lava-lamp-bg path[data-lava-capped="0"]').count()).toBe(20);
  43  | 
  44  |   const rest = await snapshotBlobs(page);
  45  |   const restTop = new Map(rest.map(b => [b.id, b.top]));
  46  | 
  47  |   // scroll past full rise (rise = min(800/700, 1) = 1 → the cap is HARD)
  48  |   await page.locator('.home-content-wrapper').evaluate(el => el.scrollTo({ top: 800 }));
  49  |   await expect(page.locator('#app-container.lava-lamp-background.scrolled')).toBeAttached();
  50  |   await expect
  51  |     .poll(() => page.locator('.fixed-header').evaluate(el => el.getBoundingClientRect().top))
  52  |     .toBeLessThan(60);
  53  | 
  54  |   const headerBottom = await page
  55  |     .locator('.fixed-header')
  56  |     .evaluate(el => el.getBoundingClientRect().bottom);
  57  |   const ceiling = headerBottom - OVERSHOOT_PX - TOL; // screen y grows downward
  58  | 
  59  |   // let the ≤33ms anim frame apply the new rise before the first strict check
  60  |   await expect
  61  |     .poll(async () => {
  62  |       const blobs = await snapshotBlobs(page);
  63  |       return Math.min(...blobs.filter(b => b.capped).map(b => b.top));
  64  |     })
  65  |     .toBeGreaterThanOrEqual(ceiling);
  66  | 
  67  |   // the cap must hold at every animation phase — sample while the lava morphs
  68  |   for (let sample = 0; sample < 3; sample++) {
  69  |     const blobs = await snapshotBlobs(page);
  70  | 
  71  |     for (const b of blobs.filter(x => x.capped)) {
  72  |       expect(b.top, `capped blob ${b.id} crossed the ceiling`).toBeGreaterThanOrEqual(ceiling);
  73  |     }
  74  | 
  75  |     // capped copy-column hills actually ROSE (they aren't parked): the best
  76  |     // riser among clusters 1/2 must have climbed well past anim-sway noise
  77  |     // (~±20px). 80 not 100: the 2026-07 a11y/copy edits shifted the copy
  78  |     // column's rest geometry a few px and the best riser now peaks ~96.
  79  |     const columnRise = Math.max(
  80  |       ...blobs
  81  |         .filter(b => /^c[12]-/.test(b.id))
  82  |         .map(b => restTop.get(b.id) - b.top),
  83  |     );
  84  |     expect(columnRise, 'copy-column hills should rise toward the ceiling').toBeGreaterThanOrEqual(80);
  85  | 
  86  |     // the exempt pillar still pokes ABOVE the header line…
  87  |     const pillar = blobs.find(b => b.id === 'c0-0');
  88  |     expect(pillar.top, 'pillar should stay above the header line').toBeLessThan(headerBottom);
  89  |     // …but rises SLOWLY now (old behavior climbed ≈680px; new peaks ≈300px
  90  |     // including parallax and breathing)
  91  |     expect(restTop.get('c0-0') - pillar.top, 'pillar must rise slowly').toBeLessThan(450);
  92  | 
  93  |     await page.waitForTimeout(700);
  94  |   }
  95  | 
  96  |   // scrolling back re-lowers the hills: a mid-column blob returns near its rest top
  97  |   await page.locator('.home-content-wrapper').evaluate(el => el.scrollTo({ top: 0 }));
  98  |   await expect
  99  |     .poll(async () => {
  100 |       const blobs = await snapshotBlobs(page);
  101 |       const b = blobs.find(x => /^c2-/.test(x.id));
  102 |       return Math.abs(restTop.get(b.id) - b.top);
  103 |     })
  104 |     // anim breathing keeps moving the top; "near" = within its sway envelope
  105 |     .toBeLessThan(120);
  106 | });
  107 | 
```