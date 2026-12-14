#!/usr/bin/env bash
# End-to-end test: seed a site, dry run, guard, real run, then check the data, files and HTTP.
# Usage: run.sh <site dir> (made by install.sh)
set -euo pipefail
SITE=$(cd "$1" && pwd)
KIT=$(cd "$(dirname "$0")" && pwd)
cd "$SITE"
set -a; . ./.env; set +a
IDS="$SITE/ci-ids.json"

if [ -d vendor/silverstripe/framework/src/PolyExecution ]; then
  BUILD=(vendor/bin/sake db:build --flush)
  TASK=(vendor/bin/sake tasks:blur-local-data)
  CONFIRM=--confirm
else
  BUILD=(vendor/bin/sake dev/build flush=1)
  TASK=(vendor/bin/sake dev/tasks/blur-local-data)
  CONFIRM=confirm=1
fi
fail() { echo "FAIL: $*"; exit 1; }

echo "== Build and seed"
"${BUILD[@]}" >/dev/null
php "$KIT/seed.php" "$IDS"
"${BUILD[@]}" >/dev/null

echo "== HTTP before blurring"
bash "$KIT/http-check.sh" "$IDS" 8080 || fail "site is broken before blurring"
# taken after the HTTP check, which logs in (login attempts) and resizes images
BEFORE=$(php "$KIT/snapshot.php")

echo "== Dry run changes nothing"
"${TASK[@]}" | tee dry-run.log
grep -q 'Dry run complete' dry-run.log || fail "dry run did not complete"
[ "$(php "$KIT/snapshot.php")" = "$BEFORE" ] || fail "dry run changed data or files"

echo "== Refuses without LOCAL_DATA_BLURRER_ALLOWED"
LOCAL_DATA_BLURRER_ALLOWED=false "${TASK[@]}" "$CONFIRM" | tee guard.log || true
grep -q 'Refusing to change data' guard.log || fail "guard message missing"
[ "$(php "$KIT/snapshot.php")" = "$BEFORE" ] || fail "guarded run changed data or files"

echo "== Blur"
"${TASK[@]}" "$CONFIRM" | tee run.log
grep -q '== Done' run.log || fail "run did not complete"
"${BUILD[@]}" >/dev/null

echo "== Check data and files"
php "$KIT/assert.php" "$IDS"

echo "== HTTP after blurring"
bash "$KIT/http-check.sh" "$IDS" 8080 || fail "site is broken after blurring"

echo "== Second run is safe"
"${TASK[@]}" "$CONFIRM" > run2.log
grep -q '== Done' run2.log || { cat run2.log; fail "second run did not complete"; }
php "$KIT/assert.php" "$IDS" > /dev/null || fail "second run broke the result"

echo "All end-to-end checks passed"
