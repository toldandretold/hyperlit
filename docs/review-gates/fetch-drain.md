# Fetch responses get drained

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Every `fetch()` Response must have its body consumed** → `drainResponse()` from `resources/js/utilities/drainResponse.ts`, or a real `.json()`/`.text()`/`.blob()`; reading `.ok`/`.status` does NOT drain, and an undrained body holds the connection so the page never reaches network-idle. *Guardrail:* `tests/javascript/architecture/noUndrainedFetch.test.js`. Details: §"Fetch responses get drained".

## Details

An unconsumed `Response` body is not free: the browser keeps the request in-flight and holds its connection open (HTTP/1.1 allows only 6 per origin), and Playwright never fires `requestfinished`, so a page carrying ONE undrained response can never reach network-idle. Reading `.ok` or `.status` does NOT drain it, and neither does `.catch(() => {})` — only consuming the BODY releases it.

This is a gate because it shipped twice. `utilities/auth/session.ts` threw on a 429 without reading the body (2026-09-08), leaving a dangling socket on every rate-limited anon page load. Then `scrolling/pageViewTelemetry.ts` discarded a 401 on every home-page entry (2026-09-16) and ~30 e2e specs across unrelated folders (divEditor, footnotes, …) died on `goto('/')` + `waitForLoadState('networkidle')` — the failures named the wrong subsystem for as long as it took to find the real cause. The recurring shape is an endpoint whose NON-2xx branch is a ROUTINE outcome (`401` "no identity yet", `429` "slow down") called by code that only cares whether it worked.

**When writing any `fetch()`, check:** the response is wrapped with `await drainResponse(await fetch(...))` (it returns the same Response, so `.ok`/`.status` keep working), or chained `.then(drainResponse)` for fire-and-forget, or the body is genuinely used. `drainResponse` READS the body rather than cancelling the stream, because cancelling would abort the transfer and defeat the prefetch callers that fetch purely to warm the HTTP cache. A site that reads the body only on its ERROR path (`throw new Error(... await res.text())`) is still a leak on every SUCCESS — read it unconditionally into a local and use that local in the throw.

Guardrail (runs in `npm run test:run`, no server): `tests/javascript/architecture/noUndrainedFetch.test.js` scans comment/string-masked source for any fetch whose Response is discarded or assigned-but-never-read. Zero tolerance, not a ratchet — a drain is a one-line change, so there is no debt to pay down; the `ALLOWLIST` is deliberately empty. Scanner lives in `tests/javascript/architecture/helpers/fetchDrainScan.js`. Diagnostic for the live symptom: track Playwright's `request` vs `requestfinished` events and print what is still in-flight after `networkidle` times out — if the failure's page snapshot shows a FULLY RENDERED page, it is an in-flight request, not a load failure and not DNS.
