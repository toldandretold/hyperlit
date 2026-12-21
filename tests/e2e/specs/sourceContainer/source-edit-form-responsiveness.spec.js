// @ts-check
// Source panel edit form: instant feedback on press, saves never wait on the
// network (desktop, mouse, CPU 4×). Test bodies in ./suites/editFormSuite.js.
// Run: npm run test:e2e -- specs/sourceContainer
import { defineEditFormSuite } from './suites/editFormSuite.js';

defineEditFormSuite({ touch: false, cpuRate: 4, formBudgetMs: 600 });
