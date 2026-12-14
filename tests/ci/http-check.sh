#!/usr/bin/env bash
# Front end and logged-in CMS smoke test. Usage (from the site root): http-check.sh <ids.json> [port]
set -uo pipefail
IDS=$1
PORT=${2:-8080}
B="http://127.0.0.1:$PORT"
JAR=$(mktemp)
OUT=$(mktemp)
FAILURES=0
id() { php -r '$i = json_decode(file_get_contents($argv[1]), true); echo $i[$argv[2]];' "$IDS" "$1"; }

php -S "127.0.0.1:$PORT" -t public public/index.php >/dev/null 2>&1 &
PID=$!
trap 'kill $PID 2>/dev/null; rm -f "$JAR" "$OUT"' EXIT
for _ in $(seq 1 30); do curl -s -o /dev/null "$B/" && break; sleep 1; done

fetch() { curl -sL -o "$OUT" -w '%{http_code}' -b "$JAR" -c "$JAR" "$@"; }
expect() {
  local label=$1 url=$2 code errors
  code=$(fetch "$B$url")
  errors=$(grep -ci 'fatal error\|\[Emergency\]\|\[User Error\]\|Uncaught\|\[Warning\]' "$OUT")
  if [ "$code" = 200 ] && [ "$errors" = 0 ]; then
    echo "  ok    $label $url"
  else
    echo "  FAIL  $label $url -> HTTP $code, $errors error(s)"
    FAILURES=$((FAILURES + 1))
  fi
}

echo "HTTP"
expect front "/$(id about_url)/"
expect front "/$(id news_url)/"
fetch "$B/Security/login" >/dev/null
TOKEN=$(grep -o 'name="SecurityID" value="[^"]*"' "$OUT" | head -1 | sed 's/.*value="//;s/"$//')
fetch -X POST "$B/Security/login/default/LoginForm" \
  --data-urlencode "Email=$SS_DEFAULT_ADMIN_USERNAME" --data-urlencode "Password=$SS_DEFAULT_ADMIN_PASSWORD" \
  --data-urlencode "SecurityID=$TOKEN" --data-urlencode "action_doLogin=Log in" >/dev/null
for url in /admin/pages/ "/admin/pages/edit/show/$(id about)" "/admin/pages/edit/show/$(id embargoed)" \
  "/admin/pages/history/show/$(id news)" /admin/assets/ /admin/security/; do
  expect cms "$url"
done
if ! grep -q 'cms-menu\|cms-container' "$OUT"; then
  echo "  FAIL  not logged in to the CMS"
  FAILURES=$((FAILURES + 1))
fi
exit $FAILURES
