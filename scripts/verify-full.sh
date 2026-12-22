#!/usr/bin/env bash
#
# THE "did I break anything" button. Runs every automated suite, in order, and
# prints one summary at the end:
#
#     npm run verify:full
#
# It expects `npm run dev:all` to be RUNNING in another terminal (server, queue
# workers, Vite, Mailpit) — it never starts its own, so it can't fight yours.
# It checks that first and refuses to start (naming what's missing) rather than
# letting e2e specs time out or silently skip.
#
#   0. preflight      — dev server, Vite, import worker, config not cached, .env.e2e
#   1. seed fixtures  — every idempotent `php artisan e2e:seed-*` the e2e specs need
#   2. viz + no-cycle gate (npm run viz:idb)
#   3. typecheck (tsc --noEmit)
#   4. JS unit tests (vitest run)
#   5. bundle TDZ probe (npm run test:tdz)
#   6. PHP suite (php artisan test)
#   7. Python conversion unit tests (python3 -m pytest)
#   8. e2e (npm run test:e2e — every project, incl. billing + security)
#   9. a11y report merge
#
# Suites run strictly ONE AT A TIME: concurrent artisan/pytest/playwright runs
# deadlock on the shared Postgres. A failing suite does NOT stop the run — you get
# the whole picture in one go. Exits non-zero if anything failed.
#
# Takes a long time (the e2e suite dominates). Deliberately NOT included:
#   - npm run test:perf (needs a production build, not the Vite dev server)
#   - tests/conversion/run_regression.py (the fixture corpus; run it after
#     conversion changes)
#   - real paid LLM tests (RUN_LIVE_SPEND=1, RUN_AI_BRAIN_LIVE=1)

set -uo pipefail
cd "$(dirname "$0")/.."

ENV_E2E="tests/e2e/.env.e2e"

declare -a NAMES=() RESULTS=() TIMES=()
overall=0

fmt_secs() { printf '%dm%02ds' $(( $1 / 60 )) $(( $1 % 60 )); }

# Per-step output logs for this run (the newest 3 runs are kept).
VERIFY_LOG_ROOT="storage/logs/verify-full"
VERIFY_LOG_DIR="$VERIFY_LOG_ROOT/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$VERIFY_LOG_DIR"
ls -1d "$VERIFY_LOG_ROOT"/*/ 2>/dev/null | sort -r | tail -n +4 | xargs -I{} rm -rf {}
FAILED_LOGS=()

run() {
  local name="$1"; shift
  printf '\n\033[1;36m━━━ %s ━━━\033[0m\n' "$name"
  local t0=$SECONDS
  # Every step's output is also written to a log, so a failure in a long run can be read
  # afterwards without re-running the suite (the PHP suite takes 11 minutes).
  local log="$VERIFY_LOG_DIR/$(printf '%s' "$name" | tr -c 'A-Za-z0-9.' '-' | tr -s '-' | sed 's/-$//').log"
  "$@" 2>&1 | tee "$log"
  if [ "${PIPESTATUS[0]}" -eq 0 ]; then
    RESULTS+=("ok")
  else
    RESULTS+=("FAIL")
    overall=1
    FAILED_LOGS+=("$log")
  fi
  NAMES+=("$name"); TIMES+=("$(( SECONDS - t0 ))")
}

# ── 0. preflight ────────────────────────────────────────────────────────────
printf '\033[1;36m━━━ 0. preflight ━━━\033[0m\n'
problems=()

env_get() { # value of KEY from .env.e2e (empty if absent)
  [ -f "$ENV_E2E" ] || return 0
  grep -E "^$1=" "$ENV_E2E" | tail -1 | cut -d= -f2-
}

if [ ! -f "$ENV_E2E" ]; then
  problems+=("$ENV_E2E is missing (see tests/e2e/README.md → Prerequisites)")
else
  for key in E2E_BASE_URL E2E_USER_EMAIL E2E_USER_PASSWORD E2E_READER_BOOK E2E_READER_BOOK_2 \
             E2E_TEST_USERNAME E2E_AIREVIEW_BOOK E2E_AIREVIEW_HYPERCITE E2E_ENCRYPTED_BOOK \
             E2E_A11Y_BOOK E2E_TRANSLATION_BOOK; do
    [ -n "$(env_get "$key")" ] || problems+=("$ENV_E2E has no $key")
  done
fi

BASE_URL="$(env_get E2E_BASE_URL)"; BASE_URL="${BASE_URL:-https://hyperlit.test}"
code="$(curl -sk -o /dev/null -w '%{http_code}' --max-time 15 "$BASE_URL/" || true)"
[ "$code" = "200" ] || problems+=("dev server did not answer 200 at $BASE_URL/ (got '${code}') — is dev:all running?")

if [ -f public/hot ]; then
  hot="$(tr -d '[:space:]' < public/hot)"
  # Vite may be pinned to a LAN IP that is unreachable; the e2e config maps it to
  # 127.0.0.1, so probe the port locally.
  # Probe with the hot file's own scheme — Vite serves HTTPS (mkcert) here, and a
  # plain-http probe of a TLS port gets an empty reply (curl exit 52) every time.
  port="$(printf '%s' "$hot" | sed -E 's#.*:([0-9]+)/?$#\1#')"
  scheme="$(printf '%s' "$hot" | sed -E 's#^(https?)://.*#\1#')"
  [ "$scheme" = "https" ] || scheme="http"
  curl -sk -o /dev/null --max-time 5 "${scheme}://127.0.0.1:${port}/@vite/client" \
    || problems+=("Vite dev server not reachable on port ${port} (public/hot says $hot)")
else
  problems+=("public/hot is missing — Vite dev server (npm run dev) is not running")
fi

ps_out="$(ps ax -o command)"
printf '%s' "$ps_out" | grep -Eq 'queue:work.*--queue=imports,default' \
  || problems+=("no 'queue:work --queue=imports,default' worker — imports would hang (dev:all IMP panes)")

[ ! -f bootstrap/cache/config.php ] \
  || problems+=("Laravel config is cached (bootstrap/cache/config.php) — run: php artisan config:clear")

if ! lsof -i :1025 -P -n -sTCP:LISTEN >/dev/null 2>&1; then
  printf '  \033[33m!\033[0m Mailpit not listening on :1025 (only matters for mail-sending flows)\n'
fi

if [ "${#problems[@]}" -gt 0 ]; then
  printf '\n\033[1;31mPreflight failed — fix these and re-run:\033[0m\n'
  for p in "${problems[@]}"; do printf '  \033[31m✗\033[0m %s\n' "$p"; done
  exit 2
fi
printf '  \033[32m✓\033[0m dev server, Vite, import worker, config, .env.e2e all OK\n'

# ── 1. seeds ────────────────────────────────────────────────────────────────
seed_all() {
  local ok=0 cmd
  for cmd in e2e:seed-fixtures e2e:seed-user-shelves e2e:seed-archivist-answer \
             e2e:seed-hypercite-console e2e:seed-hypercite-soak e2e:seed-journal-lint e2e:seed-shelf-workbench \
             e2e:seed-translation-fixture e2e:seed-foreign-single; do
    printf '  → php artisan %s\n' "$cmd"
    if ! php artisan "$cmd" >/dev/null; then
      printf '    \033[31m✗ %s failed\033[0m\n' "$cmd"
      ok=1
    fi
  done
  return $ok
}

run "1. seed e2e fixtures"                        seed_all
run "2. viz + no-cycle gate (npm run viz:idb)"    npm run viz:idb
run "3. typecheck (tsc --noEmit)"                 npx tsc --noEmit
run "4. JS unit tests (vitest run)"               npx vitest run
run "5. bundle TDZ probe (npm run test:tdz)"      npm run test:tdz
run "6. PHP suite (php artisan test)"             php artisan test
run "7. Python conversion unit tests (pytest)"    python3 -m pytest
# The e2e run's artifacts are SNAPSHOTTED after the run: tests/e2e/test-results/ and report/ are
# wiped by the next Playwright invocation, so re-running one failed spec to check it used to
# destroy the only screenshot / page snapshot of the failure. Last 3 runs are kept.
E2E_KEEP_DIR="tests/e2e/verify-runs"
E2E_SNAPSHOT=""
e2e_all() {
  local rc=0
  npm run test:e2e || rc=$?
  E2E_SNAPSHOT="$E2E_KEEP_DIR/$(date +%Y%m%d-%H%M%S)"
  mkdir -p "$E2E_SNAPSHOT"
  [ -d tests/e2e/test-results ] && cp -R tests/e2e/test-results "$E2E_SNAPSHOT/" 2>/dev/null
  [ -d tests/e2e/report ] && cp -R tests/e2e/report "$E2E_SNAPSHOT/" 2>/dev/null
  # keep the newest 3 snapshots
  ls -1d "$E2E_KEEP_DIR"/*/ 2>/dev/null | sort -r | tail -n +4 | xargs -I{} rm -rf {}
  return $rc
}

run "8. e2e (npm run test:e2e, all projects)"     e2e_all
run "9. a11y report merge"                        node tests/e2e/scripts/merge-a11y-report.mjs

# ── summary ─────────────────────────────────────────────────────────────────
printf '\n\033[1m══════════ verify:full summary ══════════\033[0m\n'
for i in "${!NAMES[@]}"; do
  t="$(fmt_secs "${TIMES[$i]}")"
  if [ "${RESULTS[$i]}" = "ok" ]; then
    printf '  \033[32m✓\033[0m %-48s %s\n' "${NAMES[$i]}" "$t"
  else
    printf '  \033[31m✗ %-48s\033[0m %s\n' "${NAMES[$i]}" "$t"
  fi
done
printf '  total %s\n' "$(fmt_secs "$SECONDS")"
printf '\n  (The e2e skip summary is printed at the end of step 8 above; HTML report: tests/e2e/report/)\n'
printf '  step logs: %s\n' "$VERIFY_LOG_DIR"
for f in "${FAILED_LOGS[@]}"; do printf '    ✗ %s\n' "$f"; done
if [ -n "$E2E_SNAPSHOT" ]; then
  printf '  e2e artifacts kept in %s (survives re-running a spec)\n' "$E2E_SNAPSHOT"
  failed_dirs="$(find "$E2E_SNAPSHOT/test-results" -maxdepth 2 -name error-context.md 2>/dev/null | xargs -n1 dirname 2>/dev/null | xargs -n1 basename 2>/dev/null)"
  if [ -n "$failed_dirs" ]; then
    printf '  e2e failures (each dir has error-context.md + screenshot):\n'
    printf '%s\n' "$failed_dirs" | sed 's/^/    • /'
  fi
fi

if [ "$overall" -eq 0 ]; then
  printf '\n\033[1;32mALL SUITES PASSED.\033[0m\n'
else
  printf '\n\033[1;31mSOMETHING FAILED — see the ✗ section(s) above.\033[0m\n'
fi
exit "$overall"
