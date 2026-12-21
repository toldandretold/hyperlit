// @ts-check
// Source panel: nothing moves after it opens (desktop, mouse). Test bodies in
// ./suites/stabilitySuite.js — the phone and iPad runs are specs/mobile/
// and specs/tablet/source-panel.spec.js.
// Run: npm run test:e2e -- specs/sourceContainer
import { defineStabilitySuite } from './suites/stabilitySuite.js';

defineStabilitySuite({ touch: false, cpuRate: 1, openBudgetMs: 300 });
