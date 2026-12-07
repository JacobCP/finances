#!/usr/bin/env bash
# Bring a clone to a runnable state: dependencies installed, a database with a
# test user in it, assets built.
#
# Runs at the start of every Claude Code session, local and cloud, via the
# SessionStart hook in .claude/settings.json. That means it has to be idempotent
# and it has to be fast — every step below is skipped when its result is already
# on disk, so the second run costs about a second.
#
# It deliberately does not start any servers. Nothing survives between sessions
# in a cloud sandbox, and the agent needs to control them anyway; AGENTS.md says
# how.
set -euo pipefail
cd "$(dirname "$0")/.."

if ! command -v php >/dev/null 2>&1 || ! command -v composer >/dev/null 2>&1; then
  cat >&2 <<'MSG'
agent-setup: this project needs PHP and Composer on the machine.

  sudo apt install -y php8.3-cli php8.3-sqlite3 php8.3-mbstring php8.3-xml \
    php8.3-curl php8.3-zip php8.3-intl php8.3-gd php8.3-bcmath composer unzip
MSG
  exit 1
fi

# Composer refuses to load plugins as root, and refusing means aborting the
# whole command — so in a container that runs as root (Claude Code's cloud
# sandbox does) `composer shot` and `composer dev` die before their script
# runs, with a message about plugins that names neither. `composer check`
# happens to survive, which is worse: the failure looks specific to one script
# rather than to being root.
#
# .claude/settings.json sets COMPOSER_ALLOW_SUPERUSER for the agent's own
# shell. This covers everything else that sources this file's environment, and
# is a no-op for the human running as themselves.
if [ "$(id -u)" = 0 ]; then export COMPOSER_ALLOW_SUPERUSER=1; fi

# A file check is not enough here: vendor/ can exist and still be unusable — a
# lock file resolved against a different PHP version looks exactly like this, and
# exits zero. Booting artisan is the cheap way to ask whether it actually works.
#
# But working is not the same as current. A vendor/ primed from somewhere else —
# a baked image, a restored cache, a directory copied from another checkout —
# boots perfectly well while missing a package added to composer.lock since.
# That is not hypothetical: it is how larastan went missing here, and it took
# `composer check` red with it while every test passed. So ask the lock, not
# just the autoloader. Same lesson as the Filament assets below: a fast path
# has to check what it is skipping.
vendor_is_current() {
  php artisan --version >/dev/null 2>&1 || return 1
  php -r '
    $lock = @json_decode(@file_get_contents("composer.lock"), true);
    $installed = @json_decode(@file_get_contents("vendor/composer/installed.json"), true);
    if (! $lock || ! $installed) { exit(1); }
    $have = array_column($installed["packages"] ?? [], "version", "name");
    foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $p) {
      // Listed, at the version the lock asks for, and actually on disk. Names
      // alone would pass a vendor/ restored from an older lock, where every
      // package is present and several are the wrong version.
      if (($have[$p["name"]] ?? null) !== $p["version"]) { exit(1); }
      if (! is_dir("vendor/" . $p["name"])) { exit(1); }
    }
    exit(0);
  '
}

# The prune is what stops a cloud install leaving 3.5G of git history in vendor/
# — see scripts/prune-vendor-histories.sh for why there is any. Only after an
# install that actually ran: the scan is not free, and this hook runs at the
# start of every session.
if ! vendor_is_current; then
  composer install --no-interaction --prefer-dist
  bash scripts/prune-vendor-histories.sh
fi

# The same hazard as vendor/ above — and for a while this file made, four lines
# on, the exact mistake it had just finished warning about. `[ -d node_modules ]`
# is satisfied by any node_modules at all, including one that predates a
# dependency the project has since added. Ask npm what it actually installed.
# scripts/setup-selftest.sh proves that check can still fail.
npm_installed=0
if ! node scripts/node-modules-current.mjs; then
  npm install --no-fund --no-audit
  npm_installed=1
fi

if [ ! -f .env ]; then
  cp .env.example .env
  php artisan key:generate --force
fi

# Name the app after its repository, once. A hook gets no arguments, so the
# repository name is the only name available — and it is the right one: it is
# what you typed into GitHub when you made the repo.
#
# Two guards, because this hook also runs in laravel-starter itself, where a
# rename would be vandalism. The repository must not be named laravel-starter,
# and the placeholder landing page must still be there — rename.sh deletes it,
# so this fires exactly once per app and never again.
origin=$(git remote get-url origin 2>/dev/null || true)
repo=$(basename -s .git "${origin:-}")
if [ -n "$repo" ] && [ "$repo" != "laravel-starter" ] && [ -f resources/views/welcome.blade.php ]; then
  # acme-dispatch -> Acme Dispatch
  title=$(printf '%s' "$repo" | tr '_-' '  ' | sed 's/\b\(.\)/\u\1/g')
  bash scripts/rename.sh "$title" ||
    echo "agent-setup: rename failed — run scripts/rename.sh yourself" >&2
fi

# SQLite, which is not in git, so a fresh clone has no database at all.
if [ ! -f database/database.sqlite ]; then
  touch database/database.sqlite
  php artisan migrate --force --seed        # test@example.com / password
fi

# Blade and Tailwind changes need a build before the page reflects them, and
# your own edits to files that already exist are still on you. But a manifest
# built before an entry the project has since gained is not a manifest for this
# project, and a file check cannot tell the difference — which is the second
# half of how fonts.css broke: the stale manifest satisfied this line while
# missing the entry every page asks for. So rebuild when the inputs moved,
# which is what adding an entry to vite.config.js or changing a package does.
if [ ! -f public/build/manifest.json ] ||
   [ "$npm_installed" = 1 ] ||
   [ vite.config.js -nt public/build/manifest.json ] ||
   [ package-lock.json -nt public/build/manifest.json ]; then
  npm run build
fi

# The admin panel's own CSS and JS are not in git either. Composer publishes
# them from post-autoload-dump, which means they arrive with an install and
# not otherwise — so priming vendor/ any other way (a baked image, a restored
# cache, a copied directory) sends the fast path above straight past them and
# /admin renders as an unstyled ruin. It has its own idempotency check for
# that reason: gating it on the install is what caused the problem.
[ -d public/js/filament ] || php artisan filament:assets

# Static analysis is a phar with no git source, so composer cannot install it
# here and scripts/phpstan.sh fetches it instead. Doing it now rather than
# during the first `composer check` means a machine that cannot reach it says
# so during setup, where there is room to explain, instead of halfway through
# the command an agent runs before reporting back.
bash scripts/phpstan.sh ensure

# The browser scripts/shot.mjs drives. Prints and exits when already present.
#
# This used to end in `|| true` with the output thrown away, which is the exact
# failure AGENTS.md warns about: the download host (cdn.playwright.dev) is
# blocked on some networks, setup reported success anyway, and the first
# `composer shot` of the session died at launch. Say what happened instead.
# Not fatal — an app whose screenshots do not work still runs and still tests.
if ! pw=$(npx --yes playwright install chromium 2>&1); then
  # shot.mjs falls back to a Chromium the machine already has; when there is
  # one, this is a note rather than a problem. Keep the list in step with the
  # one in scripts/shot.mjs.
  fallback=
  for c in "${SHOT_CHROME:-}" /opt/pw-browsers/chromium /usr/bin/chromium \
           /usr/bin/chromium-browser /usr/bin/google-chrome; do
    if [ -n "$c" ] && [ -x "$c" ]; then fallback=$c; break; fi
  done

  if [ -n "$fallback" ]; then
    echo "agent-setup: playwright could not fetch its own browser; shot will use $fallback" >&2
  else
    {
      echo "agent-setup: playwright could not fetch a browser, so composer shot will fail."
      echo "             Install one by hand, or set SHOT_CHROME to a Chromium already here."
      printf '%s\n' "$pw" | tail -3 | sed 's/^/             /'
    } >&2
  fi
fi
