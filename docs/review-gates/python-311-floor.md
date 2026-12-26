# Python syntax floor is production's 3.11

Moved out of `CLAUDE.md` (2026-12-26). `CLAUDE.md` keeps a short version and points here.

## The rule (review checklist entry)

**Python must parse on 3.11** (prod's interpreter) even though dev machines run 3.12+ — no PEP 701 f-strings (backslash / quote reuse / newline / comment inside `{…}`). *Guardrail (pytest, not vitest):* `tests/conversion/unit/test_python_version_floor.py`. Details: §"Python syntax floor is production's 3.11".

## Details

Dev machines run Python 3.12+, the droplet runs 3.11. PEP 701 (new in 3.12) relaxed the f-string grammar, so code that imports fine locally can be a hard **SyntaxError** on prod — and because it's a *syntax* error it fires at import time and kills the whole conversion/OCR run, not one code path. That shipped: `pdf_shared.py` used `f"{… re.sub(r'\s+', '', …)}"` and every PDF import on prod died with "f-string expression part cannot include a backslash", with the retry loop just re-hitting it three times.

**Rules:** inside an f-string replacement field (`{…}`), no backslash, no reuse of the enclosing quote character, no newline, no comment. Hoist the offending piece out — a module-level `re.compile(...)` constant (the `_WS_RUN_RE` pattern in `pdf_shared.py`), a local variable, or `'…'` inside a `f"…"`. Same discipline applies to any other 3.12-only syntax; if the droplet's interpreter is upgraded, bump `MIN_PY` in the gate.

Guardrail (runs in **pytest** — `python3 -m pytest`, not vitest): `tests/conversion/unit/test_python_version_floor.py` tokenizer-scans every file under `app/Python` for PEP 701-only constructs (works with no 3.11 installed) and, when a `python3.11` binary is on PATH, additionally compiles every file with it — the ground truth, which also catches non-f-string grammar drift. Quick manual check of the same thing: `python3.11 -m compileall -q app/Python`.
