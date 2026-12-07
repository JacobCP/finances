#!/usr/bin/env bash
# Look at what you built. One command:
#
#   composer shot -- /messages /dashboard
#
# Builds the assets if a view changed since the last build, reuses a dev server
# if one is already up and starts a throwaway one if not, signs in as the seeded
# account, and screenshots at 375 and 1440. Exits non-zero on a console error, a
# failed request, or horizontal overflow on mobile — so a clean exit means more
# than a nice-looking image.
#
# This drives scripts/shot.mjs, which does the browser work and nothing else.
#
# Set BASE_URL to shoot a server you are already running; leave it unset and
# this starts its own on a free port and stops it again. SHOT_LOGIN, SHOT_EMAIL
# and SHOT_PASSWORD default to what agent-setup.sh seeds.
set -euo pipefail
cd "$(dirname "$0")/.."

started=

cleanup() { [ -n "$started" ] && kill "$started" 2>/dev/null; return 0; }
trap cleanup EXIT

# PHP rather than curl: PHP is already a hard requirement of this project and
# curl is not. /up is Laravel's health endpoint, wired in bootstrap/app.php.
answering() {
  php -r '$c = stream_context_create(["http" => ["timeout" => 2, "ignore_errors" => true]]);
          exit(@file_get_contents($argv[1], false, $c) === false ? 1 : 0);' -- "$base/up"
}

# A screenshot of a stale build is worse than no screenshot: it looks like
# evidence. Rebuild whenever anything under resources/ is newer than the
# manifest, which is the "I just edited a view" case.
manifest=public/build/manifest.json
if [ ! -f "$manifest" ] || [ -n "$(find resources -type f -newer "$manifest" -print -quit)" ]; then
  echo "· building assets"
  npm run build >/dev/null
fi

# Never guess at a server we did not start. A port that answers /up is some
# Laravel app, not necessarily *this* one — two agents on two worktrees both
# reaching for :8000 is how you screenshot somebody else's branch and believe
# it. So: reuse only what you were explicitly pointed at, otherwise take a
# port nobody is on.
if [ -n "${BASE_URL:-}" ]; then
  base="$BASE_URL"
  answering || {
    echo "shot: BASE_URL is set to $base but nothing answered at $base/up" >&2
    exit 1
  }
  echo "· using the server at $base"
else
  port="${SHOT_PORT:-$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0", $e, $m);
      echo explode(":", stream_socket_get_name($s, false))[1];')}"
  base="http://127.0.0.1:$port"
  echo "· starting php artisan serve on port $port"
  php artisan serve --port="$port" >/dev/null 2>&1 &
  started=$!
  for _ in $(seq 40); do
    answering && break
    sleep 0.25
  done
  answering || {
    echo "shot: the server we started on port $port never answered at $base/up" >&2
    exit 1
  }
fi

# --guest: do not sign in. Without it the login and register screens redirect
# to the dashboard and you get a file called login--375.png containing the
# dashboard, with a clean exit — a screenshot that is confidently the wrong
# page. shot.mjs signs in only when all three of these are set, so emptying
# SHOT_LOGIN is enough; it ignores the flag itself.
login="${SHOT_LOGIN:-/login}"
for a in "$@"; do
  [ "$a" = "--guest" ] && login=
done

BASE_URL="$base" \
SHOT_LOGIN="$login" \
SHOT_EMAIL="${SHOT_EMAIL:-test@example.com}" \
SHOT_PASSWORD="${SHOT_PASSWORD:-password}" \
  node scripts/shot.mjs "$@"
