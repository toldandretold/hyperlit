// @ts-check
// Source panel on an iPAD (tablet-touch projects, portrait + landscape: real
// touch taps, CPU 4×). Same bodies as specs/sourceContainer/ — see
// suites/stabilitySuite.js and suites/editFormSuite.js.
// Run: npm run test:e2e -- --project=tablet-touch --project=tablet-touch-landscape specs/tablet/source-panel.spec.js
import { test } from '../../fixtures/navigation.fixture.js';
import { defineStabilitySuite } from '../sourceContainer/suites/stabilitySuite.js';
import { defineEditFormSuite } from '../sourceContainer/suites/editFormSuite.js';

test.describe('stability', () => defineStabilitySuite({ touch: true, cpuRate: 4, openBudgetMs: 600 }));
test.describe('edit form', () => defineEditFormSuite({ touch: true, cpuRate: 4, formBudgetMs: 600 }));
